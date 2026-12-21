<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreTicketRequest;
use App\Http\Resources\ApiEnum;
use App\Http\Resources\TicketDetailResource;
use App\Http\Resources\TicketListResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\TicketActionRules;
use App\Services\TicketWorkflowService;
use App\Services\TicketViews;
use App\Support\MobileClient;
use App\Support\RichText;
use App\Support\TicketListTabs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Requests: list (the panel's tabs and filters), detail, opening and the
 * choices each step offers. Visibility is the panel's own scope.
 */
class TicketController extends Controller
{
    public function __construct(private TicketActionRules $rules) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()->can('view_any_team::ticket'), 403);

        $request->validate([
            'tab' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'array'],
            'status.*' => ['integer'],
            'priority' => ['nullable', 'integer'],
            'ticket_type_id' => ['nullable', 'integer'],
            'team_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'sla_breached' => ['nullable', 'boolean'],
            'created_from' => ['nullable', 'date'],
            'created_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
        ]);

        $user = $request->user();
        $tab = (string) $request->input('tab', TicketListTabs::defaultKey($user));

        $tickets = app(TicketViews::class)->withNoteCounts(TicketListTabs::query($user, $tab), $user)
            ->with(['ticketType', 'team', 'employee', 'createdBy.employee', 'currentCycle.workCalendar'])
            ->when(! MobileClient::knowsStepsV2($request), fn (Builder $q) => $q->where('status', '!=', TaskStatusEnum::PENDING_APPROVAL))
            ->when($request->filled('status'), fn (Builder $q) => $q->whereIn('status', (array) $request->input('status')))
            ->when($request->filled('priority'), fn (Builder $q) => $q->where('priority', $request->integer('priority')))
            ->when($request->filled('ticket_type_id'), fn (Builder $q) => $q->where('ticket_type_id', $request->integer('ticket_type_id')))
            ->when($request->filled('team_id'), fn (Builder $q) => $q->where('team_id', $request->integer('team_id')))
            ->when($request->filled('sla_breached'), fn (Builder $q) => $q->slaBreached($request->boolean('sla_breached')))
            ->when($request->filled('created_from'), fn (Builder $q) => $q->whereDate('created_at', '>=', $request->date('created_from')))
            ->when($request->filled('created_to'), fn (Builder $q) => $q->whereDate('created_at', '<=', $request->date('created_to')))
            ->when($request->filled('search'), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('ticket_no', 'like', '%'.$request->input('search').'%')
                ->orWhere('title', 'like', '%'.$request->input('search').'%')
                ->orWhere('description', 'like', '%'.$request->input('search').'%')))
            ->latest('id')
            ->paginate($request->integer('per_page', 20));

        return TicketListResource::collection($tickets);
    }

    public function show(Request $request, int $ticket): TicketDetailResource
    {
        $ticket = $this->visibleTicket($request, $ticket);
        app(TicketViews::class)->record($ticket, $request->user());

        return new TicketDetailResource($ticket);
    }

    public function store(StoreTicketRequest $request): JsonResponse
    {
        $data = $request->validated();
        $team = Team::query()->active()->with('ticketType')->findOrFail($data['team_id']);
        $allowedKeys = collect($team->ticketType->form_fields ?? [])->pluck('key')->all();
        $location = $team->ticketType->location_requirement ?? LocationRequirementEnum::Optional;

        if ($location === LocationRequirementEnum::Required && (blank($data['area_id'] ?? null) || blank($data['sub_area_id'] ?? null))) {
            throw ValidationException::withMessages(['area_id' => __('validation.required', ['attribute' => __('ui.location')])]);
        }

        try {
            $ticket = app(TicketWorkflowService::class)->open(
                $request->user(),
                $team,
                TaskPriorityEnum::from((int) $data['priority']),
                RichText::clean('<p>'.nl2br(e(trim($data['description'])), false).'</p>'),
                array_intersect_key($data['custom_fields'] ?? [], array_flip($allowedKeys)),
                array_filter([
                    // Optional here: an app not updated yet sends no subject.
                    'title' => filled($data['title'] ?? null) ? trim($data['title']) : null,
                    ...($location === LocationRequirementEnum::Hidden ? [] : [
                        'area_id' => $data['area_id'] ?? null,
                        'sub_area_id' => $data['sub_area_id'] ?? null,
                    ]),
                ]),
                $data['watchers'] ?? [],
                (bool) ($data['notify_manager'] ?? false),
                (bool) ($data['request_approval'] ?? false),
            );
        } catch (TicketWorkflowException $exception) {
            throw ValidationException::withMessages([$exception->field ?? 'team_id' => $exception->getMessage()]);
        }

        foreach ($request->file('attachments', []) as $file) {
            if ($file instanceof UploadedFile) {
                $ticket->addMedia($file)->toMediaCollection('task_attachments');
            }
        }

        return (new TicketDetailResource($this->load($ticket->fresh())))
            ->additional(['message' => __('ui.request_created', ['no' => $ticket->ticket_no])])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * The choices behind the steps the person may take now: who to assign
     * to, where to transfer, which topics and locations to resolve with.
     */
    public function options(Request $request, int $ticket): JsonResponse
    {
        $ticket = $this->visibleTicket($request, $ticket);
        $user = $request->user();
        $data = [];

        if ($this->rules->allows(TicketActionRules::ASSIGN, $ticket, $user)) {
            $data['assignees'] = $this->rules->assignableEmployees($ticket)
                ->map(fn (Employee $employee): array => [
                    'id' => $employee->id,
                    'name' => $employee->name,
                    'label' => TicketActionRules::assigneeLabel($employee),
                    'signed_in' => $employee->panelUser() !== null,
                ])
                ->values();
        }

        if ($this->rules->allows(TicketActionRules::TRANSFER, $ticket, $user)) {
            $data['transfer_teams'] = $this->rules->transferTeams($ticket)
                ->map(fn (Team $team): array => ['id' => $team->id, 'name' => $team->name, 'ticket_type' => $team->ticketType?->name])
                ->values();
        }

        if ($this->rules->allows(TicketActionRules::RESOLVE, $ticket, $user)) {
            $data['resolve'] = [
                'topics' => $ticket->team?->topics()->active()->orderBy('name')->get(['id', 'name']) ?? [],
                'topic_required' => (bool) $ticket->team?->topics()->active()->exists(),
                'location_requirement' => ApiEnum::of($ticket->ticketType?->resolve_location_requirement ?? LocationRequirementEnum::Hidden),
                'area_id' => $ticket->area_id,
                'sub_area_id' => $ticket->sub_area_id,
                // Group /lookups areas with this company first.
                'requester_company_id' => $ticket->createdBy?->employee?->company_id ?? $ticket->area?->company_id,
            ];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * A request the person may open, with what the detail shows.
     */
    public static function visibleTicketFor(Request $request, int $id): Ticket
    {
        abort_unless($request->user()->can('view_team::ticket'), 403);

        return self::load(Ticket::query()->visibleInTeamWorkflow($request->user())->findOrFail($id));
    }

    private function visibleTicket(Request $request, int $id): Ticket
    {
        return self::visibleTicketFor($request, $id);
    }

    private static function load(Ticket $ticket): Ticket
    {
        return $ticket->load([
            'ticketType', 'team', 'employee', 'createdBy.employee', 'area', 'subArea', 'topic',
            'currentCycle.workCalendar', 'watchers', 'assignments.employee', 'statusHistories.changedBy.employee', 'statusHistories.onBehalfOf', 'media',
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ExemptionReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Exceptions\TicketWorkflowException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\TicketActionRequest;
use App\Http\Resources\TicketDetailResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\SlaExemptionService;
use App\Services\TicketActionRules as Actions;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use App\Support\RequesterManagers;
use Illuminate\Http\JsonResponse;
use App\Models\TicketStatusHistory;
use App\Support\MobileClient;

/**
 * One step on a request, exactly as the panel's button does it: allowed
 * only when TicketActionRules says so, carried out by the same services
 * (which check the rule again). Answers with the request as it is now.
 */
class TicketActionController extends Controller
{
    public function __construct(
        private Actions $rules,
        private TicketWorkflowService $workflow,
    ) {}

    public function store(TicketActionRequest $request, int $ticket, string $action): JsonResponse
    {
        $user = $request->user();
        $record = TicketController::visibleTicketFor($request, $ticket);

        abort_unless($this->rules->allows($action, $record, $user), 403);

        $data = $request->validated();
        $this->carryOut($action, $record, $data, $user);

        $visible = Ticket::query()->visibleInTeamWorkflow($user)->whereKey($record->id)->exists();

        return response()->json([
            'message' => __('ui.action_done'),
            // After a transfer or a change of hands the person may no longer
            // see the request; the app then goes back to the list.
            'data' => $visible ? new TicketDetailResource(TicketController::visibleTicketFor($request, $record->id)) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function carryOut(string $action, Ticket $ticket, array $data, User $user): void
    {
        match ($action) {
            Actions::SELF_ASSIGN => $this->workflow->selfAssign($ticket, $user),
            Actions::ASSIGN => $this->workflow->assign($ticket, Employee::query()->findOrFail($data['employee_id']), $user, $data['note'] ?? null),
            Actions::START_WORK => $this->workflow->startWork($ticket, $user),
            Actions::HOLD => $this->workflow->hold($ticket, $user, (string) $data['reason'],
                filled($data['note'] ?? null) ? $data['note'] : __('ui.hold_note_from_old_app')),
            Actions::RESUME => $this->workflow->resume($ticket, $user),
            Actions::RESOLVE => $this->workflow->resolve(
                $ticket,
                $user,
                $data['note'],
                filled($data['topic_id'] ?? null) ? (int) $data['topic_id'] : null,
                array_intersect_key($data, array_flip(['area_id', 'sub_area_id'])),
            ),
            Actions::CONFIRM => $this->workflow->confirm(
                $ticket,
                $user,
                filled($data['satisfaction'] ?? null) ? (int) $data['satisfaction'] : null,
                $data['comment'] ?? null,
            ),
            Actions::REJECT_RESOLUTION => $this->workflow->rejectResolution($ticket, $user, $data['reason']),
            Actions::REOPEN => $this->workflow->reopen($ticket, $user, $data['reason']),
            // An app not updated yet has no "Cevap Ver": any note of the
            // requester still answers the hold there.
            Actions::COMMENT => app(TicketCommentService::class)->addComment(
                $ticket,
                $user,
                $data['note'],
                filled($data['parent_id'] ?? null) ? (int) $data['parent_id'] : null,
                ! MobileClient::knowsStepsV2(request()),
            ),
            Actions::EDIT_NOTE => app(TicketCommentService::class)->editNote(
                TicketStatusHistory::query()->where('ticket_id', $ticket->id)->findOrFail((int) $data['history_id']),
                $user,
                $data['note'],
            ),
            Actions::TRANSFER => $this->workflow->transfer($ticket, Team::query()->findOrFail($data['team_id']), $user, $data['reason']),
            Actions::REJECT => $this->workflow->reject($ticket, $user, RejectionReasonEnum::from($data['reason']), $data['note'] ?? null),
            Actions::REQUEST_EXEMPTION => app(SlaExemptionService::class)->request(
                $ticket->currentCycle()->firstOrFail(),
                $user,
                ExemptionReasonEnum::from($data['reason']),
                $data['note'],
            ),
            Actions::CANCEL => $this->workflow->cancel($ticket, $user, $data['reason']),
            Actions::RELEASE => $this->workflow->release($ticket, $user, $data['reason']),
            Actions::APPROVE => app(ApprovalService::class)->approve($ticket, $user, $data['note'] ?? null, (bool) ($data['escalate'] ?? false)),
            Actions::DECLINE_APPROVAL => app(ApprovalService::class)->decline($ticket, $user, $data['reason']),
            Actions::OVERRIDE_APPROVAL => $data['decision'] === 'approve'
                ? app(ApprovalService::class)->approve($ticket, $user, $data['reason'], (bool) ($data['escalate'] ?? false), override: true)
                : app(ApprovalService::class)->decline($ticket, $user, $data['reason'], override: true),
            Actions::ADD_WATCHERS => $this->workflow->addWatchers($ticket, $user, [
                ...($data['watchers'] ?? []),
                // "Yöneticimi de ekle": only the requester's own managers.
                ...(! empty($data['notify_manager']) && $this->workflow->isRequester($ticket, $user) ? RequesterManagers::reachable($user)->pluck('id')->all() : []),
            ]),
            Actions::REMOVE_WATCHER => $this->workflow->removeWatcher($ticket, $user, (int) $data['employee_id']),
            default => throw TicketWorkflowException::notAllowed(),
        };
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ExemptionReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamResource;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiEnum;
use App\Models\Area;
use App\Models\Employee;
use App\Models\HoldReason;
use App\Models\Team;
use App\Models\TicketType;
use App\Support\AreaOptions;
use App\Support\MobileClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the app's forms are built from: request types with their teams and
 * own fields, locations, priorities and the reasons of each step.
 */
class LookupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $companyId = $request->user()?->employee?->company_id;

        return response()->json(['data' => [
            'ticket_types' => TicketType::query()
                ->active()
                ->with(['teams' => fn ($query) => $query->active()->orderBy('name')])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (TicketType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                    'description' => $type->description,
                    'color' => $type->color,
                    'location_requirement' => ApiEnum::of($type->location_requirement),
                    'resolve_location_requirement' => ApiEnum::of($type->resolve_location_requirement),
                    'cc_required' => (bool) $type->cc_required,
                    'approval_levels' => (int) $type->approval_levels,
                    'form_fields' => array_values($type->form_fields ?? []),
                    'teams' => $type->teams->map(fn (Team $team): array => ['id' => $team->id, 'name' => $team->name])->values(),
                ])
                ->values(),
            // Grouped by company in the app; the person's own company first.
            'areas' => AreaOptions::areas($companyId)
                ->load(['subAreas' => fn ($query) => $query->orderBy('name')])
                ->map(fn (Area $area): array => [
                    'id' => $area->id,
                    'name' => $area->name,
                    'company' => $area->company ? ['id' => $area->company->id, 'name' => $area->company->name] : null,
                    'sub_areas' => $area->subAreas->map(fn ($subArea): array => ['id' => $subArea->id, 'name' => $subArea->name])->values(),
                ])
                ->values(),
            'own_company_id' => $companyId,
            'priorities' => ApiEnum::options(TaskPriorityEnum::class),
            'statuses' => array_values(array_map(fn ($status): array => ApiEnum::of($status), array_filter(ListTeamTickets::STATUSES,
                fn ($status): bool => $status !== TaskStatusEnum::PENDING_APPROVAL || MobileClient::knowsStepsV2($request)))),
            'hold_reasons' => HoldReason::query()->active()->ordered()->get()
                ->map(fn (HoldReason $reason): array => ['value' => $reason->code, 'label' => $reason->name, 'note_hint' => $reason->note_hint])
                ->values(),
            'rejection_reasons' => ApiEnum::options(RejectionReasonEnum::class),
            'exemption_reasons' => ApiEnum::options(ExemptionReasonEnum::class),
        ]]);
    }

    /**
     * People who can be added as CC (same list as the panel), by name or
     * e-mail.
     */
    public function watcherCandidates(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $people = TeamTicketResource::watcherCandidates()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->limit(30)
            ->get()
            ->map(fn (Employee $employee): array => ['id' => $employee->id, 'name' => $employee->name, 'label' => TeamResource::employeeLabel($employee)]);

        return response()->json(['data' => $people->values()]);
    }
}

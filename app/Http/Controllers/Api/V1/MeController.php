<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Ticket;
use App\Services\ApprovalService;
use App\Support\MobileClient;
use App\Support\RequesterManagers;
use App\Support\TicketListTabs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in person, what they may do and their request lists (the
 * panel's tabs, with counts).
 */
class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $employee = $user->employee;
        $canView = $user->can('view_any_team::ticket');

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $employee?->name ?? $user->name,
            'email' => $user->email,
            'title' => $employee?->title,
            'department' => $employee?->department,
            'company' => $employee?->company?->name ?? $employee?->company_name,
            'permissions' => [
                'view_requests' => $canView,
                'create_requests' => $user->can('create_team::ticket'),
                'view_all_requests' => $user->hasRole('super_admin') || $user->can('ticket.view.all'),
                'view_company_requests' => $user->can('ticket.view.company'),
            ],
            'tabs' => $canView ? collect(TicketListTabs::for($user))
                // The approval tabs are for apps that know approvals.
                ->when(! MobileClient::knowsStepsV2($request), fn ($tabs) => $tabs->except(['approvals', 'pending_approvals']))
                ->map(fn (array $tab, string $key): array => [
                    'key' => $key,
                    'label' => $tab['label'],
                    'count' => ($tab['scope'])(Ticket::query()->visibleInTeamWorkflow($user))->count(),
                ])
                ->values() : [],
            'default_tab' => TicketListTabs::defaultKey($user),
            // Who would approve a request of theirs, level by level (for the form).
            'approvers' => collect(app(ApprovalService::class)->preview($user, 2))
                ->map(fn (array $level, int $no): array => ['level' => $no, 'source' => $level['source'], 'names' => $level['names']])
                ->values(),
            'managers' => RequesterManagers::reachable($user)
                ->map(fn (Employee $manager): array => ['id' => $manager->id, 'name' => $manager->name])
                ->values(),
        ]]);
    }
}

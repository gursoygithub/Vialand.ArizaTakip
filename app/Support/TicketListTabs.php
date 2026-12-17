<?php

namespace App\Support;

use App\Enums\TaskStatusEnum;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\DelegationService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The request list's views (agreement §7): assigned to me, my teams (incl.
 * the pool), teams I supervise, opened by me, CC and everything visible.
 * Shared by the panel tabs and the mobile API so both list the same.
 */
class TicketListTabs
{
    /**
     * Unfinished requests: what "active only" views keep.
     *
     * @var array<int, TaskStatusEnum>
     */
    public const ACTIVE_STATUSES = [
        TaskStatusEnum::OPEN,
        TaskStatusEnum::ASSIGNED,
        TaskStatusEnum::IN_PROGRESS,
        TaskStatusEnum::ON_HOLD,
        TaskStatusEnum::RESOLVED,
    ];

    /**
     * The views this user has, in display order. Each scope narrows a
     * query that is already limited to what the user may see.
     *
     * @return array<string, array{label: string, icon: string, scope: Closure(Builder): Builder}>
     */
    public static function for(?User $user): array
    {
        $employeeIds = $user?->employeeIds() ?? [];
        $tabs = [];

        if ($employeeIds !== []) {
            $tabs['assigned'] = self::tab(__('ui.tab_assigned_to_me'), 'heroicon-o-user',
                fn (Builder $q) => $q->whereIn('employee_id', $employeeIds), activeOnly: true);

            $memberTeams = DB::table('team_members')->whereIn('employee_id', $employeeIds)->pluck('team_id');

            if ($memberTeams->isNotEmpty()) {
                $tabs['team'] = self::tab(__('ui.tab_my_teams'), 'heroicon-o-user-group',
                    fn (Builder $q) => $q->whereIn('team_id', $memberTeams), activeOnly: true);
            }

            // Teams they supervise or manage for somebody (delegation).
            $supervised = collect(app(DelegationService::class)->managedTeamIds($user));

            if ($supervised->isNotEmpty()) {
                $tabs['supervised'] = self::tab(__('ui.tab_supervised_teams'), 'heroicon-o-shield-check',
                    fn (Builder $q) => $q->whereIn('team_id', $supervised), activeOnly: true);
            }
        }

        // Requests waiting for the user's approval (or a grantor's, as delegate).
        if ($user !== null && app(ApprovalService::class)->scopeWaitingFor(Ticket::query(), $user)->exists()) {
            $tabs['approvals'] = self::tab(__('ui.tab_my_approvals'), 'heroicon-o-shield-check',
                fn (Builder $q) => app(ApprovalService::class)->scopeWaitingFor($q, $user));
        }

        // Administrators see every request still waiting, to chase it.
        if ($user?->hasRole('super_admin') || $user?->can('ticket.view.all') || $user?->can(ApprovalService::PERMISSION_OVERRIDE)) {
            $tabs['pending_approvals'] = self::tab(__('ui.tab_pending_approvals'), 'heroicon-o-clock',
                fn (Builder $q) => $q->where('status', TaskStatusEnum::PENDING_APPROVAL));
        }

        $tabs['created'] = self::tab(__('ui.tab_created_by_me'), 'heroicon-o-pencil-square',
            fn (Builder $q) => $q->where('created_by', $user?->id));

        if ($employeeIds !== [] && DB::table('ticket_watchers')->whereIn('employee_id', $employeeIds)->exists()) {
            $tabs['watching'] = self::tab(__('ui.tab_watching'), 'heroicon-o-eye',
                fn (Builder $q) => $q->whereIn('id', DB::table('ticket_watchers')->whereIn('employee_id', $employeeIds)->select('ticket_id')));
        }

        $tabs['all'] = ['label' => __('ui.all'), 'icon' => 'heroicon-o-queue-list', 'scope' => fn (Builder $query): Builder => $query];

        return $tabs;
    }

    public static function defaultKey(?User $user): string
    {
        return match (true) {
            (bool) $user?->employee => 'assigned',
            $user?->hasRole('super_admin') || $user?->can('ticket.view.all') => 'all',
            default => 'created',
        };
    }

    /**
     * Requests the user may see in the given view.
     */
    public static function query(?User $user, string $key): Builder
    {
        $tab = self::for($user)[$key] ?? self::for($user)['all'];

        return ($tab['scope'])(Ticket::query()->visibleInTeamWorkflow($user));
    }

    /**
     * @return array{label: string, icon: string, scope: Closure(Builder): Builder}
     */
    private static function tab(string $label, string $icon, Closure $scope, bool $activeOnly = false): array
    {
        return [
            'label' => $label,
            'icon' => $icon,
            'scope' => function (Builder $query) use ($scope, $activeOnly): Builder {
                $scope($query);

                return $activeOnly ? $query->whereIn('status', self::ACTIVE_STATUSES) : $query;
            },
        ];
    }
}

<?php

namespace App\Support;

use App\Enums\TaskStatusEnum;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\DelegationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What waits for this person right now, in groups that never overlap: the
 * dashboard's numbers and its list both come from here, so they agree.
 */
class MyWork
{
    /** A request to approve or decline (also as a delegate). */
    public const APPROVE = 'approve';

    /** The team asked the requester something and waits. */
    public const ANSWER = 'answer';

    /** Resolved: the requester confirms it or says it is not. */
    public const CONFIRM = 'confirm';

    /** Assigned to them. */
    public const ASSIGNED = 'assigned';

    /** Unassigned, in a team they belong to or manage. */
    public const POOL = 'pool';

    public const GROUPS = [self::APPROVE, self::ANSWER, self::CONFIRM, self::ASSIGNED, self::POOL];

    /** @var array<int, int> */
    private array $employeeIds;

    /** @var array<int, int> */
    private array $teamIds;

    public function __construct(private User $user)
    {
        $this->employeeIds = $user->employeeIds();
        $this->teamIds = $this->employeeIds === [] ? [] : DB::table('team_members')
            ->whereIn('employee_id', $this->employeeIds)->pluck('team_id')
            ->merge(app(DelegationService::class)->managedTeamIds($user))
            ->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Belongs to a team or manages one.
     */
    public function hasTeam(): bool
    {
        return $this->teamIds !== [];
    }

    public function query(?string $group = null): Builder
    {
        return Ticket::query()
            ->visibleInTeamWorkflow($this->user)
            ->where(function (Builder $query) use ($group): void {
                foreach ($group === null ? self::GROUPS : [$group] as $name) {
                    $query->orWhere(fn (Builder $q) => $this->narrow($q, $name));
                }
            });
    }

    /**
     * @return array<string, int> by group
     */
    public function counts(): array
    {
        return array_combine(self::GROUPS, array_map(fn (string $group): int => $this->query($group)->count(), self::GROUPS));
    }

    /**
     * The group of a request of query().
     */
    public static function groupOf(Ticket $ticket, User $user): string
    {
        return match (true) {
            $ticket->status === TaskStatusEnum::PENDING_APPROVAL => self::APPROVE,
            $ticket->status === TaskStatusEnum::RESOLVED => self::CONFIRM,
            $ticket->status === TaskStatusEnum::OPEN => self::POOL,
            in_array((int) $ticket->employee_id, $user->employeeIds(), true) => self::ASSIGNED,
            default => self::ANSWER,
        };
    }

    private function narrow(Builder $query, string $group): Builder
    {
        $mine = $this->employeeIds === [] ? [0] : $this->employeeIds;

        return match ($group) {
            self::APPROVE => app(ApprovalService::class)->scopeWaitingFor($query, $this->user),
            // As TicketCommentService::mayAnswerHold().
            self::ANSWER => $query->where('status', TaskStatusEnum::ON_HOLD)
                ->where('created_by', $this->user->id)
                ->where(fn (Builder $q) => $q->whereNull('employee_id')->orWhereNotIn('employee_id', $mine))
                ->whereHas('holdReason', fn (Builder $q) => $q->where('waits_for_requester', true)),
            self::CONFIRM => $query->where('status', TaskStatusEnum::RESOLVED)->where('created_by', $this->user->id),
            self::ASSIGNED => $query->whereIn('employee_id', $mine)
                ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD]),
            self::POOL => $query->where('status', TaskStatusEnum::OPEN)->whereIn('team_id', $this->teamIds === [] ? [0] : $this->teamIds),
        };
    }
}

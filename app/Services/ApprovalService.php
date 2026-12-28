<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Models\Delegation;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketStatusHistory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manager approval before a request reaches its team.
 *
 * Rules:
 *  - The type (and the topic picked) sets the levels; nobody can lower them.
 *    The requester may ask for an approval the rule does not need, and a
 *    first-level approver may send it on to the second level.
 *  - Approvers are the requester's first- and second-level HR managers.
 *    Where HR has nobody, the approvers of last resort (permission
 *    ticket.approval.fallback), else the administrators: a request is never
 *    stopped and an approval never skipped.
 *  - Any one approver of a level decides it; a running delegation with the
 *    "Talep onayı" right lets the delegate decide for the grantor. Nothing
 *    is handed over by itself.
 *  - The same person on both levels approves once.
 *  - While waiting the team does not see the request and no SLA time runs;
 *    the clock starts with the last approval.
 */
class ApprovalService
{
    public const PERMISSION_FALLBACK = 'ticket.approval.fallback';

    /**
     * "Yönetici müdahalesi": deciding a level instead of its approvers
     * (they cannot be reached). Always with a reason, shown as such, and
     * the approvers are told.
     */
    public const PERMISSION_OVERRIDE = 'ticket.approval.override';

    public function __construct(
        private OrgUnitService $org,
        private DelegationService $delegations,
        private TeamTicketNotifier $notifier,
    ) {}

    // ── The rule ────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $customFields
     */
    public function levelsFor(Team $team, array $customFields, bool $requested = false): int
    {
        $levels = $team->ticketType?->approvalLevelsFor($customFields) ?? 0;

        return min(2, max($levels, $requested ? 1 : 0));
    }

    /**
     * Who would decide each level for the requester, for the form.
     *
     * @return array<int, array{source: string, names: array<int, string>}>
     */
    public function preview(User $requester, int $levels): array
    {
        $preview = [];

        for ($level = 1; $level <= $levels; $level++) {
            [$source, $employees, $users] = $this->candidatesFor($requester, $level);
            $preview[$level] = [
                'source' => $source,
                'names' => [...$employees->pluck('name')->all(), ...$users->pluck('name')->all()],
            ];
        }

        return $preview;
    }

    /**
     * Whether the person can ever be asked to approve (an HR manager, or an
     * approver of last resort): what makes "Talep onayı" theirs to delegate.
     */
    public function mayEverApprove(Employee $person): bool
    {
        if ($this->org->isManager($person)) {
            return true;
        }

        $user = $person->panelUser();

        return $user !== null && ($user->hasRole('super_admin') || $user->can(self::PERMISSION_FALLBACK));
    }

    // ── The steps ───────────────────────────────────────────────────────

    /**
     * Sends a freshly opened request to its first level.
     */
    public function start(Ticket $ticket, User $requester): void
    {
        $this->openLevel($ticket, $requester, 1, null);
    }

    /**
     * Approves the level waiting. $escalate sends a one-level request on to
     * the second level too.
     */
    public function approve(Ticket $ticket, User $actor, ?string $note = null, bool $escalate = false, bool $override = false): Ticket
    {
        [$approval, $onBehalfOf] = $this->decidable($ticket, $actor, $override, $note);

        $ticket = DB::transaction(function () use ($ticket, $actor, $note, $escalate, $approval, $onBehalfOf, $override): Ticket {
            $approval->update([
                'status' => TicketApproval::APPROVED,
                'decided_by' => $actor->id,
                'on_behalf_of_employee_id' => $onBehalfOf?->id,
                'overridden' => $override,
                'note' => filled($note) ? trim($note) : null,
                'decided_at' => CarbonImmutable::now(),
            ]);

            if ($escalate && $approval->level === 1 && $ticket->approval_levels < 2) {
                $ticket->forceFill(['approval_levels' => 2])->save();
            }

            $this->history($ticket, $actor, __('ui.history_approval_approved', ['level' => $approval->level])
                .($override ? ' · '.__('ui.approval_overridden') : '').(filled($note) ? "\n".trim($note) : ''), onBehalfOf: $onBehalfOf);

            if ($approval->level < $ticket->approval_levels) {
                // An override answers for this level only: the next one asks again.
                $decider = $override ? null : ($onBehalfOf ?? $actor->employee);
                $this->openLevel($ticket->fresh(), $ticket->createdBy, $approval->level + 1, $decider);

                return $ticket->fresh();
            }

            return $this->toTeam($ticket->fresh(), $actor, $onBehalfOf);
        });

        if ($override) {
            $this->tellOverridden($approval->fresh('ticket'), $actor);
        }

        return $ticket;
    }

    public function decline(Ticket $ticket, User $actor, string $note, bool $override = false): Ticket
    {
        if (trim($note) === '') {
            throw TicketWorkflowException::reasonRequired();
        }

        [$approval, $onBehalfOf] = $this->decidable($ticket, $actor, $override, $note);

        $ticket = DB::transaction(function () use ($ticket, $actor, $note, $approval, $onBehalfOf, $override): Ticket {
            $now = CarbonImmutable::now();

            $approval->update([
                'status' => TicketApproval::DECLINED,
                'decided_by' => $actor->id,
                'on_behalf_of_employee_id' => $onBehalfOf?->id,
                'overridden' => $override,
                'note' => trim($note),
                'decided_at' => $now,
            ]);

            $ticket->forceFill([
                'status' => TaskStatusEnum::REJECTED,
                'closed_at' => $now,
                'closed_by' => $actor->id,
                'closure_reason' => 'approval_declined',
            ])->save();

            $this->history($ticket, $actor, __('ui.history_approval_declined', ['level' => $approval->level])
                .($override ? ' · '.__('ui.approval_overridden') : '')."\n".trim($note), TaskStatusEnum::PENDING_APPROVAL, TaskStatusEnum::REJECTED, $onBehalfOf);

            return $ticket->fresh();
        });

        $this->notifier->dispatch(TeamTicketEventEnum::ApprovalDeclined, $ticket, $actor, ['note' => trim($note)]);

        if ($override) {
            $this->tellOverridden($approval->fresh('ticket'), $actor);
        }

        return $ticket;
    }

    /**
     * Whether the user may decide the waiting level instead of its
     * approvers ("Yönetici müdahalesi"): with the right, never on their
     * own request, and not when they are an approver anyway.
     */
    public function mayOverride(Ticket $ticket, User $user): bool
    {
        return $ticket->status === TaskStatusEnum::PENDING_APPROVAL
            && (int) $ticket->created_by !== (int) $user->id
            && $user->can(self::PERMISSION_OVERRIDE)
            && $this->decision($ticket, $user) === null
            && $ticket->approvals()->where('status', TicketApproval::PENDING)->exists();
    }

    /**
     * The requester (or an administrator) withdraws a request still
     * waiting for approval.
     */
    public function cancel(Ticket $ticket, User $actor, string $reason): Ticket
    {
        if ($ticket->status !== TaskStatusEnum::PENDING_APPROVAL
            || ! ((int) $ticket->created_by === (int) $actor->id || $actor->hasRole('super_admin'))) {
            throw TicketWorkflowException::notAllowed();
        }

        if (trim($reason) === '') {
            throw TicketWorkflowException::reasonRequired();
        }

        $waiting = $ticket->approvals()->where('status', TicketApproval::PENDING)->get();
        $approvers = $waiting->flatMap(fn (TicketApproval $approval): Collection => $this->approverRecipients($approval))->unique($this->personKey(...))->values();

        $ticket = DB::transaction(function () use ($ticket, $actor, $reason): Ticket {
            $now = CarbonImmutable::now();
            $ticket->approvals()->where('status', TicketApproval::PENDING)->update(['status' => TicketApproval::CANCELLED, 'decided_at' => $now]);
            $ticket->forceFill([
                'status' => TaskStatusEnum::CANCELLED,
                'closed_at' => $now,
                'closed_by' => $actor->id,
                'closure_reason' => 'cancelled',
            ])->save();

            $this->history($ticket, $actor, trim($reason), TaskStatusEnum::PENDING_APPROVAL, TaskStatusEnum::CANCELLED);

            return $ticket->fresh();
        });

        $this->notifier->dispatch(TeamTicketEventEnum::Cancelled, $ticket, $actor, [
            'approvers' => $approvers->all(),
            'note' => trim($reason),
        ]);

        return $ticket;
    }

    /**
     * Once a day: approvers who have not decided for a working day hear
     * again.
     *
     * @return int reminders sent
     */
    public function remind(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;

        TicketApproval::query()
            ->where('status', TicketApproval::PENDING)
            ->where(fn ($query) => $query->whereNull('reminded_at')->where('created_at', '<=', $now->subDay())
                ->orWhere('reminded_at', '<=', $now->subDay()))
            ->whereHas('ticket', fn ($query) => $query->where('status', TaskStatusEnum::PENDING_APPROVAL))
            ->with('ticket')
            ->get()
            ->each(function (TicketApproval $approval) use ($now, &$sent): void {
                $this->tellApprovers($approval, TeamTicketEventEnum::ApprovalReminder);
                $approval->update(['reminded_at' => $now]);
                $sent++;
            });

        return $sent;
    }

    /**
     * Levels whose approvers can no longer act (left the company, account
     * closed) get their approvers worked out again, and the new ones hear.
     *
     * @return int levels handed on
     */
    public function refreshStuck(): int
    {
        $moved = 0;

        TicketApproval::query()
            ->where('status', TicketApproval::PENDING)
            ->whereHas('ticket', fn ($query) => $query->where('status', TaskStatusEnum::PENDING_APPROVAL))
            ->with(['ticket.createdBy', 'candidates.employee', 'candidates.user'])
            ->get()
            ->reject(fn (TicketApproval $approval): bool => $approval->candidates->contains(fn ($candidate): bool => $candidate->user_id !== null
                ? $candidate->user?->status === UserStatusEnum::ACTIVE
                : $candidate->employee !== null && $this->canSignIn($candidate->employee)))
            ->each(function (TicketApproval $approval) use (&$moved): void {
                $requester = $approval->ticket->createdBy;

                if ($requester === null) {
                    return;
                }

                [$source, $employees, $users] = $this->candidatesFor($requester, $approval->level);

                DB::transaction(function () use ($approval, $source, $employees, $users): void {
                    $approval->candidates()->delete();
                    $approval->update(['source' => $source, 'reminded_at' => null]);

                    foreach ($employees as $employee) {
                        $approval->candidates()->create(['employee_id' => $employee->id]);
                    }

                    foreach ($users as $user) {
                        $approval->candidates()->create(['user_id' => $user->id]);
                    }
                });

                $this->tellApprovers($approval->fresh('ticket'), TeamTicketEventEnum::ApprovalRequested);
                $moved++;
            });

        return $moved;
    }

    // ── Who ─────────────────────────────────────────────────────────────

    /**
     * The level waiting, if the user may decide it, and for whom.
     *
     * @return array{0: TicketApproval, 1: ?Employee}|null
     */
    public function decision(Ticket $ticket, User $user): ?array
    {
        if ($ticket->status !== TaskStatusEnum::PENDING_APPROVAL) {
            return null;
        }

        $approval = $ticket->approvals()->where('status', TicketApproval::PENDING)->with('candidates')->first();

        if ($approval === null) {
            return null;
        }

        $employeeIds = $approval->candidates->pluck('employee_id')->filter()->map(fn ($id): int => (int) $id)->all();
        $userIds = $approval->candidates->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->all();

        // Nobody approves their own request, not even for somebody else;
        // only an administrator left as the sole approver may.
        if ((int) $ticket->created_by === (int) $user->id && $approval->source !== TicketApproval::SOURCE_ADMIN) {
            return null;
        }

        if (array_intersect($user->employeeIds(), $employeeIds) !== [] || in_array((int) $user->id, $userIds, true)) {
            return [$approval, null];
        }

        $delegation = $this->delegations->approvalDelegationsFor($user)
            ->first(fn (Delegation $delegation): bool => array_intersect($delegation->grantor->personIds(), $employeeIds) !== []);

        return $delegation !== null ? [$approval, $delegation->grantor] : null;
    }

    /**
     * Requests waiting for the user's decision (theirs or as a delegate).
     */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        $employeeIds = [
            ...$user->employeeIds(),
            ...$this->delegations->approvalDelegationsFor($user)->flatMap(fn (Delegation $delegation): array => $delegation->grantor->personIds())->all(),
        ];

        return $query
            ->where('status', TaskStatusEnum::PENDING_APPROVAL)
            ->whereIn('id', DB::table('ticket_approvals')
                ->join('ticket_approval_candidates', 'ticket_approval_candidates.ticket_approval_id', '=', 'ticket_approvals.id')
                ->where('ticket_approvals.status', TicketApproval::PENDING)
                ->where(fn ($q) => $q->whereIn('ticket_approval_candidates.employee_id', $employeeIds === [] ? [0] : $employeeIds)
                    ->orWhere('ticket_approval_candidates.user_id', $user->id))
                ->select('ticket_approvals.ticket_id'));
    }

    /**
     * Requests the user is or was asked to approve (they keep seeing them).
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function involvedTicketIds(User $user)
    {
        $employeeIds = [
            ...$user->employeeIds(),
            ...$this->delegations->approvalDelegationsFor($user)->flatMap(fn (Delegation $delegation): array => $delegation->grantor->personIds())->all(),
        ];

        return $this->ticketIdsAsked($employeeIds, [$user->id]);
    }

    /**
     * Requests these records or accounts are or were asked to approve.
     *
     * @param  array<int, int>  $employeeIds
     * @param  array<int, int>  $userIds
     */
    public function ticketIdsAsked(array $employeeIds, array $userIds): \Illuminate\Database\Query\Builder
    {
        return DB::table('ticket_approvals')
            ->join('ticket_approval_candidates', 'ticket_approval_candidates.ticket_approval_id', '=', 'ticket_approvals.id')
            ->where(fn ($q) => $q->whereIn('ticket_approval_candidates.employee_id', $employeeIds)
                ->orWhereIn('ticket_approval_candidates.user_id', $userIds))
            ->select('ticket_approvals.ticket_id');
    }

    /**
     * People who may decide a level: the requester's HR managers of that
     * level, else the approvers of last resort, else the administrators.
     * Never the requester.
     *
     * @return array{0: string, 1: Collection<int, Employee>, 2: Collection<int, User>}
     */
    public function candidatesFor(User $requester, int $level): array
    {
        $own = $requester->employeeIds();
        $person = $requester->employee;
        $chain = $person ? $this->org->managerChain($person, $level) : [];
        // Only managers who can sign in (a panel account or a GYS account):
        // a request must never wait for somebody who cannot reach it.
        $managers = ($chain[$level] ?? collect())
            ->reject(fn (Employee $employee): bool => array_intersect($employee->personIds(), $own) !== [])
            ->filter(fn (Employee $employee): bool => $this->canSignIn($employee))
            ->values();

        if ($managers->isNotEmpty()) {
            return [TicketApproval::SOURCE_HR, $managers, collect()];
        }

        foreach ([TicketApproval::SOURCE_FALLBACK, TicketApproval::SOURCE_ADMIN] as $source) {
            $users = $this->usersFor($source)->reject(fn (User $user): bool => (int) $user->id === (int) $requester->id)->values();

            if ($users->isNotEmpty()) {
                $employees = $users->map(fn (User $user): ?Employee => $user->employee)->filter()->values();
                $accountsOnly = $users->filter(fn (User $user): bool => $user->employee === null)->values();

                return [$source, $employees, $accountsOnly];
            }
        }

        // Nobody else at all (the only administrator opened it, e.g. the
        // break-glass account): the administrators decide, the requester
        // among them; the history says who did. Never left without anyone.
        $admins = $this->usersFor(TicketApproval::SOURCE_ADMIN);

        return [
            TicketApproval::SOURCE_ADMIN,
            $admins->map(fn (User $user): ?Employee => $user->employee)->filter()->values(),
            $admins->filter(fn (User $user): bool => $user->employee === null)->values(),
        ];
    }

    /**
     * Whether somebody holds the approver-of-last-resort right (the deploy
     * warns when approvals are used and nobody does).
     */
    public function hasFallbackApprovers(): bool
    {
        return $this->usersFor(TicketApproval::SOURCE_FALLBACK)->isNotEmpty();
    }

    // ── Internals ───────────────────────────────────────────────────────

    /**
     * Active and able to sign in: a panel account, or a GYS (Keycloak)
     * account the first sign-in turns into one.
     */
    private function canSignIn(Employee $employee): bool
    {
        return $employee->status === ActiveStatusEnum::ACTIVE
            && ($employee->panelUser() !== null || filled($employee->keycloak_sub));
    }

    /**
     * @return Collection<int, User>
     */
    private function usersFor(string $source): Collection
    {
        // Not User::query(): it leaves the local administrator (sa) out, and
        // sa may well be the only administrator there is.
        $query = User::where('status', UserStatusEnum::ACTIVE);

        // Fallback approvers are named on purpose: super_admin holds every
        // permission row, but stands behind them as the last resort.
        return $source === TicketApproval::SOURCE_FALLBACK
            ? $query->permission(self::PERMISSION_FALLBACK)->whereDoesntHave('roles', fn ($roles) => $roles->where('name', 'super_admin'))->get()
            : $query->role('super_admin')->get();
    }

    /**
     * Opens a level; when the person who approved the level below may also
     * decide this one, it counts as approved at once.
     */
    private function openLevel(Ticket $ticket, User $requester, int $level, ?Employee $previousDecider): void
    {
        [$source, $employees, $users] = $this->candidatesFor($requester, $level);

        $approval = TicketApproval::create(['ticket_id' => $ticket->id, 'level' => $level, 'status' => TicketApproval::PENDING, 'source' => $source]);

        foreach ($employees as $employee) {
            $approval->candidates()->create(['employee_id' => $employee->id]);
        }

        foreach ($users as $user) {
            $approval->candidates()->create(['user_id' => $user->id]);
        }

        $sameDecider = $previousDecider !== null
            && $employees->contains(fn (Employee $employee): bool => array_intersect($employee->personIds(), $previousDecider->personIds()) !== []);

        if ($sameDecider) {
            $approval->update(['status' => TicketApproval::APPROVED, 'decided_at' => CarbonImmutable::now(), 'note' => __('ui.approval_same_person')]);

            if ($level < $ticket->approval_levels) {
                $this->openLevel($ticket, $requester, $level + 1, $previousDecider);
            } else {
                $this->toTeam($ticket->fresh(), null);
            }

            return;
        }

        DB::afterCommit(fn () => $this->tellApprovers($approval->fresh('ticket'), TeamTicketEventEnum::ApprovalRequested));
    }

    /**
     * Notices to the people who may decide, and to their delegates.
     */
    private function tellApprovers(TicketApproval $approval, TeamTicketEventEnum $event): void
    {
        $this->notifier->dispatch($event, $approval->ticket, null, [
            'recipients' => $this->approverRecipients($approval)->all(),
            'note' => __('ui.approval_level_note', ['level' => $approval->level]),
        ]);
    }

    /**
     * Who is told about a level: its approvers and their delegates, as each
     * delegation's notice choice says. Somebody who never signed in comes
     * as their HR record and is told by mail.
     *
     * @return Collection<int, User|Employee>
     */
    private function approverRecipients(TicketApproval $approval): Collection
    {
        $approval->loadMissing('candidates.employee', 'candidates.user');
        $employees = $approval->candidates->pluck('employee')->filter();
        $delegations = $this->delegations->approvalDelegationsOf($employees->flatMap(fn (Employee $employee): array => $employee->personIds())->unique()->values()->all());
        $handedOver = $delegations->filter(fn (Delegation $delegation): bool => $delegation->notify_mode === DelegationService::NOTIFY_DELEGATE)
            ->flatMap(fn (Delegation $delegation): array => $delegation->grantor->personIds())->all();

        return $employees
            ->reject(fn (Employee $employee): bool => array_intersect($employee->personIds(), $handedOver) !== [])
            ->map(fn (Employee $employee): User|Employee => $employee->panelUser() ?? $employee)
            ->concat($approval->candidates->pluck('user'))
            ->concat($delegations->reject(fn (Delegation $delegation): bool => $delegation->notify_mode === DelegationService::NOTIFY_GRANTOR)
                ->map(fn (Delegation $delegation): User|Employee|null => $delegation->delegate?->panelUser() ?? $delegation->delegate))
            ->filter()
            ->unique($this->personKey(...))
            ->values();
    }

    /**
     * Accounts and HR records number themselves separately.
     */
    private function personKey(User|Employee $person): string
    {
        return $person::class.':'.$person->id;
    }

    /**
     * @return array{0: TicketApproval, 1: ?Employee}
     */
    private function decidable(Ticket $ticket, User $actor, bool $override = false, ?string $note = null): array
    {
        if (! $override) {
            return $this->decision($ticket, $actor) ?? throw TicketWorkflowException::notAllowed();
        }

        if (! $this->mayOverride($ticket, $actor)) {
            throw TicketWorkflowException::notAllowed();
        }

        if (trim((string) $note) === '') {
            throw TicketWorkflowException::reasonRequired();
        }

        return [$ticket->approvals()->where('status', TicketApproval::PENDING)->firstOrFail(), null];
    }

    /**
     * The approvers hear that their level was decided for them.
     */
    private function tellOverridden(TicketApproval $approval, User $actor): void
    {
        $approval->loadMissing('candidates.employee', 'candidates.user');

        $this->notifier->dispatch(TeamTicketEventEnum::ApprovalOverridden, $approval->ticket, $actor, [
            'recipients' => $approval->candidates
                ->map(fn ($candidate): User|Employee|null => $candidate->user ?? $candidate->employee?->panelUser() ?? $candidate->employee)
                ->filter()
                ->reject(fn (User|Employee $person): bool => $person instanceof User && (int) $person->id === (int) $actor->id)
                ->unique($this->personKey(...))
                ->values()
                ->all(),
            'note' => __('ui.approval_status_'.$approval->status).': '.$approval->note,
        ]);
    }

    private function toTeam(Ticket $ticket, ?User $actor, ?Employee $onBehalfOf = null): Ticket
    {
        return app(TicketWorkflowService::class)->startAfterApproval($ticket, $actor, $onBehalfOf);
    }

    private function history(Ticket $ticket, User $actor, string $note, ?TaskStatusEnum $from = null, ?TaskStatusEnum $to = null, ?Employee $onBehalfOf = null): void
    {
        TicketStatusHistory::create([
            'ticket_id' => $ticket->id,
            'from_status' => ($from ?? $ticket->status)?->value,
            'to_status' => ($to ?? $ticket->status)?->value,
            'changed_by' => $actor->id,
            'on_behalf_of_employee_id' => $onBehalfOf?->id,
            'note' => $note,
            'kind' => $from === null && $to === null ? TicketStatusHistory::KIND_APPROVAL : null,
        ]);
    }
}

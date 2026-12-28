<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\BreachAttributionEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\SlaCycleOutcomeEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TaskTypeEnum;
use App\Enums\TeamTicketEventEnum;
use App\Exceptions\TicketWorkflowException;
use App\Models\Area;
use App\Models\Employee;
use App\Models\HoldReason;
use App\Models\SubArea;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAssignment;
use App\Models\TicketHold;
use App\Models\TicketSlaCycle;
use App\Models\TicketSlaPause;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Settings\GeneralSettings;
use App\Support\CompanyEmail;
use App\Support\RequesterManagers;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lifecycle and SLA engine for tickets created through the type/team model
 * (agreement §4–§6, decisions 5, 6, 14–17).
 *
 * Every action checks who may perform it, moves the status, keeps the
 * current SLA cycle and assignment periods consistent, writes a
 * ticket_status_histories row and mirrors the headline SLA state onto the
 * ticket (sla_deadline / sla_breached) for the existing list screens.
 */
class TicketWorkflowService
{
    private const ACTIVE_STATUSES = [
        TaskStatusEnum::OPEN,
        TaskStatusEnum::ASSIGNED,
        TaskStatusEnum::IN_PROGRESS,
        TaskStatusEnum::ON_HOLD,
    ];

    public function __construct(
        private WorkingTimeCalculator $calculator,
        private GeneralSettings $settings,
        private TeamTicketNotifier $notifier,
    ) {}

    // ── Opening ─────────────────────────────────────────────────────────

    /**
     * Open a ticket on a team. The SLA clock starts now, when the ticket
     * reaches the team — not when somebody is assigned.
     *
     * @param  array<string, mixed>  $customFields  values keyed by the type's form field keys
     * @param  array<string, mixed>  $attributes  extra ticket columns (area_id, sub_area_id, title, ...)
     * @param  array<int, int|string>  $watcherEmployeeIds  people kept informed (CC)
     * @param  bool  $notifyManager  "Yöneticimi bilgilendir": the requester's HR managers join the CC
     * @param  bool  $requestApproval  "Yöneticimin onayına gönder": an approval the rule does not ask for
     */
    public function open(
        User $requester,
        Team $team,
        TaskPriorityEnum $priority,
        string $description,
        array $customFields = [],
        array $attributes = [],
        array $watcherEmployeeIds = [],
        bool $notifyManager = false,
        bool $requestApproval = false,
    ): Ticket {
        $team->loadMissing('ticketType', 'slaPolicies', 'workCalendar');

        if ($notifyManager) {
            $watcherEmployeeIds = [...$watcherEmployeeIds, ...RequesterManagers::reachable($requester)->pluck('id')->all()];
        }

        if (! $team->is_active || ! $team->ticketType?->is_active) {
            throw TicketWorkflowException::inactiveTeam();
        }

        $this->ensureRequiredCustomFields($team, $customFields);
        $watchers = $this->watchersFor($requester, $team, $customFields, $watcherEmployeeIds);
        $approvals = app(ApprovalService::class);
        $levels = $approvals->levelsFor($team, $customFields, $requestApproval);

        $ticket = DB::transaction(function () use ($requester, $team, $priority, $description, $customFields, $attributes, $watchers, $levels, $approvals): Ticket {
            $now = CarbonImmutable::now();
            // Waiting for approval: the team does not see it, no time runs.
            $status = $levels > 0 ? TaskStatusEnum::PENDING_APPROVAL : TaskStatusEnum::OPEN;

            $ticket = Ticket::create(array_merge($attributes, [
                'ticket_type_id' => $team->ticket_type_id,
                'team_id' => $team->id,
                'type_id' => TaskTypeEnum::OPERATION,
                'priority' => $priority,
                'status' => $status,
                'description' => $description,
                'custom_fields' => $customFields ?: null,
                'custom_field_labels' => array_intersect_key(collect($team->ticketType->form_fields ?? [])->pluck('label', 'key')->all(), $customFields) ?: null,
                'approval_levels' => $levels,
                'created_by' => $requester->id,
                'user_id' => $requester->id,
                'task_date' => $attributes['task_date'] ?? $now->toDateString(),
            ]));

            TicketStatusHistory::create([
                'ticket_id' => $ticket->id,
                'from_status' => null,
                'to_status' => $status->value,
                'changed_by' => $requester->id,
            ]);

            $ticket->watchers()->attach($watchers->mapWithKeys(fn (Employee $employee): array => [
                $employee->id => ['added_by' => $requester->id],
            ])->all());

            if ($levels > 0) {
                $approvals->start($ticket, $requester);

                return $ticket->fresh();
            }

            $cycle = $this->startCycle($ticket, $team, $priority, $now, 1);
            $this->mirror($ticket, $cycle);

            return $ticket->fresh();
        });

        if ($levels === 0) {
            $this->notifier->dispatch(TeamTicketEventEnum::Opened, $ticket, $requester);
        }

        return $ticket;
    }

    /**
     * The last approval given: the request reaches its team now and its
     * clock starts.
     */
    public function startAfterApproval(Ticket $ticket, ?User $actor, ?Employee $onBehalfOf = null): Ticket
    {
        $this->ensureStatus($ticket, [TaskStatusEnum::PENDING_APPROVAL]);
        $team = $ticket->team()->with('slaPolicies', 'workCalendar', 'ticketType')->firstOrFail();

        $ticket = DB::transaction(function () use ($ticket, $team, $actor, $onBehalfOf): Ticket {
            $cycle = $this->startCycle($ticket, $team, $ticket->priority, CarbonImmutable::now(), 1);

            return $this->moveTo($ticket, TaskStatusEnum::OPEN, $actor, __('ui.history_approval_done'), $cycle,
                TeamTicketEventEnum::Opened, ['approved' => true], onBehalfOf: $onBehalfOf);
        });

        DB::afterCommit(fn () => $this->notifier->dispatch(TeamTicketEventEnum::ApprovalApproved, $ticket, $actor));

        return $ticket;
    }

    /**
     * CC people must be active and reachable by e-mail; the requester is
     * never their own CC. Types can make at least one CC mandatory.
     *
     * @param  array<string, mixed>  $customFields
     * @param  array<int, int|string>  $employeeIds
     * @return Collection<int, Employee>
     */
    private function watchersFor(User $requester, Team $team, array $customFields, array $employeeIds): Collection
    {
        $watchers = Employee::query()
            ->whereKey(array_unique(array_map('intval', $employeeIds)))
            ->when($requester->employeeIds(), fn ($query, array $ownIds) => $query->whereKeyNot($ownIds))
            ->get()
            ->unique(fn (Employee $employee): string => $employee->personKey())
            ->values();

        $withoutEmail = $watchers->reject(fn (Employee $employee): bool => CompanyEmail::isCorporate($employee->email));

        if ($withoutEmail->isNotEmpty()) {
            throw TicketWorkflowException::watcherWithoutEmail($withoutEmail->pluck('name')->implode(', '));
        }

        if ($watchers->isEmpty() && $team->ticketType->requiresWatchers($customFields)) {
            throw TicketWorkflowException::watchersRequired();
        }

        return $watchers;
    }

    // ── CC while the request runs ───────────────────────────────────────

    /**
     * The whole CC list is the requester's, the team supervisor's and
     * administrators' while the request runs. No delegation gives it: a
     * delegate does only the steps their delegation names.
     */
    public function canEditWatchers(Ticket $ticket, User $user): bool
    {
        return $ticket->isLive() && ($this->isRequester($ticket, $user)
            || $user->hasRole('super_admin')
            || ($ticket->team !== null && app(DelegationService::class)->supervises($user, $ticket->team)));
    }

    /**
     * Adding: also whoever holds the request now (somebody they need to
     * keep informed while working on it).
     */
    public function canAddWatchers(Ticket $ticket, User $user): bool
    {
        return $this->canEditWatchers($ticket, $user) || ($ticket->isLive() && $this->isAssignee($ticket, $user));
    }

    /**
     * The CC people this user may take off: all of them for the requester,
     * the supervisor and administrators; for whoever holds the request only
     * those they added themselves.
     *
     * @return Collection<int, Employee>
     */
    public function removableWatchers(Ticket $ticket, User $user): Collection
    {
        $watchers = $ticket->watchers()->with('company')->orderBy('name')->get();

        return match (true) {
            $this->canEditWatchers($ticket, $user) => $watchers,
            $ticket->isLive() && $this->isAssignee($ticket, $user) => $watchers
                ->filter(fn (Employee $watcher): bool => (int) $watcher->pivot->added_by === (int) $user->id)->values(),
            default => $watchers->take(0),
        };
    }

    /**
     * "Bilgi Verilecek Kişi Ekle": the same rules as on opening (corporate
     * e-mail, never the requester, one record per person). Kept in the
     * history; the people added are told once.
     *
     * @param  array<int, int|string>  $employeeIds
     * @return Collection<int, Employee> the people added
     */
    public function addWatchers(Ticket $ticket, User $actor, array $employeeIds): Collection
    {
        if (! $this->canAddWatchers($ticket, $actor)) {
            throw TicketWorkflowException::notAllowed();
        }

        $present = $ticket->watchers()->get()->map(fn (Employee $employee): string => $employee->personKey())->all();

        $added = Employee::query()
            ->whereKey(array_unique(array_map('intval', $employeeIds)))
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->when($ticket->createdBy?->employeeIds(), fn ($query, array $requesterIds) => $query->whereKeyNot($requesterIds))
            ->get()
            ->unique(fn (Employee $employee): string => $employee->personKey())
            ->reject(fn (Employee $employee): bool => in_array($employee->personKey(), $present, true))
            ->values();

        if ($added->isEmpty()) {
            throw TicketWorkflowException::noNewWatchers();
        }

        $withoutEmail = $added->reject(fn (Employee $employee): bool => CompanyEmail::isCorporate($employee->email));

        if ($withoutEmail->isNotEmpty()) {
            throw TicketWorkflowException::watcherWithoutEmail($withoutEmail->pluck('name')->implode(', '));
        }

        DB::transaction(function () use ($ticket, $actor, $added): void {
            $ticket->watchers()->attach($added->mapWithKeys(fn (Employee $employee): array => [
                $employee->id => ['added_by' => $actor->id],
            ])->all());

            $this->watcherHistory($ticket, $actor, __('ui.history_watchers_added', ['names' => $added->pluck('name')->implode(', ')]));
        });

        $this->notifier->dispatch(TeamTicketEventEnum::WatcherAdded, $ticket->fresh(), $actor, [
            'recipients' => $added->map(fn (Employee $employee): ?User => $employee->panelUser())->filter()->values()->all(),
            'added' => $added,
        ]);

        return $added;
    }

    /**
     * A CC person added by mistake: taken off (they stop seeing the request
     * and hearing about it), with a line in the history. A type that needs
     * a CC keeps at least one.
     */
    public function removeWatcher(Ticket $ticket, User $actor, int $employeeId): void
    {
        $watchers = $ticket->watchers()->get();
        $watcher = $this->removableWatchers($ticket, $actor)->firstWhere('id', $employeeId);

        if ($watcher === null) {
            throw TicketWorkflowException::notAllowed();
        }

        if ($watchers->count() === 1 && $ticket->ticketType?->requiresWatchers((array) $ticket->custom_fields)) {
            throw TicketWorkflowException::lastRequiredWatcher();
        }

        DB::transaction(function () use ($ticket, $actor, $watcher): void {
            $ticket->watchers()->detach($watcher->id);

            $this->watcherHistory($ticket, $actor, __('ui.history_watchers_removed', ['names' => $watcher->name]));
        });
    }

    private function watcherHistory(Ticket $ticket, User $actor, string $note): void
    {
        TicketStatusHistory::create([
            'ticket_id' => $ticket->id,
            'from_status' => $ticket->status?->value,
            'to_status' => $ticket->status?->value,
            'changed_by' => $actor->id,
            'note' => $note,
            'kind' => TicketStatusHistory::KIND_WATCHERS,
        ]);
    }

    // ── Assignment ──────────────────────────────────────────────────────

    /**
     * Supervisor assigns (or hands over) the ticket. The SLA cycle keeps
     * running — handing over never resets the clock.
     */
    public function assign(Ticket $ticket, Employee $employee, User $actor, ?string $note = null): Ticket
    {
        $this->ensureSupervisor($ticket, $actor, DelegationService::ASSIGN);
        $this->ensureStatus($ticket, [TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS]);
        $this->ensureCanWorkInTeam($ticket->team, $employee);

        if ((int) $ticket->employee_id === (int) $employee->id) {
            throw TicketWorkflowException::notAllowed();
        }

        // A whole day of approved leave (HR's work calendar): the work would
        // only wait while the team's clock runs. Off shift is allowed.
        if (app(WorkCalendarService::class)->onLeaveToday($employee)) {
            throw TicketWorkflowException::onLeave($employee->name);
        }

        return $this->handTo($ticket, $employee, $actor, selfAssigned: false, note: $note);
    }

    /**
     * Team member takes an unassigned ticket from the pool ("Üzerime Al").
     */
    public function selfAssign(Ticket $ticket, User $actor): Ticket
    {
        $this->ensureTeamTicket($ticket);
        $this->ensureStatus($ticket, [TaskStatusEnum::OPEN]);

        $team = $ticket->team;
        $employee = $actor->employee;

        if (! $team->allow_self_assign || ! $employee) {
            throw TicketWorkflowException::notAllowed();
        }

        $this->ensureCanWorkInTeam($team, $employee);

        // Taking it oneself means starting on it: one step, so nobody stops
        // at "Atandı" thinking the work has begun. The requester hears once
        // ("işleme alındı"), not "atandı" right before it.
        return DB::transaction(fn (): Ticket => $this->startWork(
            $this->handTo($ticket, $employee, $actor, selfAssigned: true),
            $actor,
        ));
    }

    // ── Work ────────────────────────────────────────────────────────────

    /**
     * Assignee starts work. The first start in a cycle stops the response
     * clock.
     */
    public function startWork(Ticket $ticket, User $actor): Ticket
    {
        $this->ensureAssignee($ticket, $actor);
        $this->ensureStatus($ticket, [TaskStatusEnum::ASSIGNED]);

        return DB::transaction(function () use ($ticket, $actor): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);

            if ($cycle->responded_at === null) {
                $cycle->responded_at = $now;
                $cycle->response_breached = $cycle->response_breached || $now->greaterThan($cycle->response_due_at);
                $cycle->save();
            }

            return $this->moveTo($ticket, TaskStatusEnum::IN_PROGRESS, $actor, null, $cycle, TeamTicketEventEnum::Started);
        });
    }

    /**
     * Pause the clock for one of the agreed reasons only.
     */
    /**
     * @param  HoldReason|string  $reason  an active reason, or its code
     */
    public function hold(Ticket $ticket, User $actor, HoldReason|string $reason, ?string $note = null): Ticket
    {
        $this->ensureAssignee($ticket, $actor);
        $this->ensureStatus($ticket, [TaskStatusEnum::IN_PROGRESS]);

        $reason = $reason instanceof HoldReason ? $reason : HoldReason::query()->where('code', $reason)->first();

        if ($reason === null || ! $reason->is_active) {
            throw TicketWorkflowException::holdReasonUnknown();
        }

        // What or whom the request waits for: the clock stops, so it is
        // always written down.
        $this->ensureReason((string) $note);

        return DB::transaction(function () use ($ticket, $actor, $reason, $note): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);

            $this->evaluateResolutionBreach($cycle, $now);
            $this->pause($cycle, TicketSlaCycle::PAUSE_HOLD, $now);

            TicketHold::create([
                'ticket_id' => $ticket->id,
                'team_id' => $cycle->team_id,
                'employee_id' => $actor->employee?->id,
                'reason' => $reason->code,
                'note' => $note,
                'started_at' => $now,
            ]);

            $ticket->hold_reason = $reason->code;
            $ticket->on_hold_since = $now;

            return $this->moveTo($ticket, TaskStatusEnum::ON_HOLD, $actor, trim($reason->name."\n".($note ?? '')), $cycle,
                TeamTicketEventEnum::Held, ['hold_reason' => $reason, 'note' => $note]);
        });
    }

    /**
     * The requester answers a request held for their information: it goes
     * on by itself and the clock runs again, so it cannot stay on hold once
     * the answer is in. Other holds wait for the assignee's "Devam Et".
     */
    public function resumeOnRequesterReply(Ticket $ticket, User $requester, ?string $reply = null): ?Ticket
    {
        if ($ticket->status !== TaskStatusEnum::ON_HOLD
            || ! $ticket->holdReason?->waits_for_requester
            || ! $this->isRequester($ticket, $requester)
            || $this->isAssignee($ticket, $requester)) {
            return null;
        }

        return DB::transaction(function () use ($ticket, $requester, $reply): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);
            $paused = $this->unpause($cycle, $now);

            $ticket->hold_reason = null;
            $ticket->on_hold_since = null;
            $ticket->total_on_hold_minutes = (int) $ticket->total_on_hold_minutes + $paused;

            return $this->moveTo($ticket, TaskStatusEnum::IN_PROGRESS, $requester, __('ui.history_requester_replied'), $cycle,
                TeamTicketEventEnum::RequesterReplied, ['note' => $reply]);
        });
    }

    public function resume(Ticket $ticket, User $actor): Ticket
    {
        $this->ensureAssigneeOrSupervisor($ticket, $actor, DelegationService::ASSIGN);
        $this->ensureStatus($ticket, [TaskStatusEnum::ON_HOLD]);

        return DB::transaction(function () use ($ticket, $actor): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);
            $paused = $this->unpause($cycle, $now);

            $ticket->hold_reason = null;
            $ticket->on_hold_since = null;
            $ticket->total_on_hold_minutes = (int) $ticket->total_on_hold_minutes + $paused;

            return $this->moveTo($ticket, TaskStatusEnum::IN_PROGRESS, $actor, null, $cycle,
                onBehalfOf: $this->isAssignee($ticket, $actor) ? null : $this->actingFor($ticket, $actor, DelegationService::ASSIGN));
        });
    }

    /**
     * Assignee reports the work done. The outcome is decided now (resolved
     * after the deadline = breach), then the clock pauses while the
     * requester confirms. Teams with topics need one picked, and the type
     * may ask for the location.
     *
     * @param  array{area_id?: int|string|null, sub_area_id?: int|string|null}  $location
     */
    public function resolve(Ticket $ticket, User $actor, ?string $note = null, ?int $topicId = null, array $location = []): Ticket
    {
        $this->ensureAssignee($ticket, $actor);
        $this->ensureStatus($ticket, [TaskStatusEnum::IN_PROGRESS]);

        $topicId = $this->topicFor($ticket, $topicId);
        [$areaId, $subAreaId] = $this->locationFor($ticket, $location);

        return DB::transaction(function () use ($ticket, $actor, $note, $topicId, $areaId, $subAreaId): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);

            $this->evaluateResolutionBreach($cycle, $now);
            $cycle->resolved_at = $now;
            $cycle->worked_minutes = $this->workedMinutes($cycle);
            $this->pause($cycle, TicketSlaCycle::PAUSE_AWAITING_CONFIRMATION, $now);

            $ticket->resolved_at = $now;
            $ticket->resolution_notes = $note;
            $ticket->topic_id = $topicId;
            $ticket->area_id = $areaId;
            $ticket->sub_area_id = $subAreaId;
            $ticket->auto_close_at = $now->addDays($this->settings->auto_close_days);

            return $this->moveTo($ticket, TaskStatusEnum::RESOLVED, $actor, $note, $cycle, TeamTicketEventEnum::Resolved, ['note' => $note]);
        });
    }

    /**
     * The topic must be an active one of the ticket's team; it may only be
     * left out when the team keeps no topics.
     */
    private function topicFor(Ticket $ticket, ?int $topicId): ?int
    {
        $topics = $ticket->team->topics()->active()->pluck('id');

        if ($topics->isEmpty()) {
            return $ticket->topic_id;
        }

        return $topics->contains($topicId) ? $topicId : throw TicketWorkflowException::topicRequired();
    }

    /**
     * Location after resolving. Not asked: unchanged. A sub area always
     * belongs to the area, and is required only where the area has any.
     *
     * @param  array{area_id?: int|string|null, sub_area_id?: int|string|null}  $location
     * @return array{0: ?int, 1: ?int}
     */
    private function locationFor(Ticket $ticket, array $location): array
    {
        $requirement = $ticket->ticketType?->resolve_location_requirement ?? LocationRequirementEnum::Hidden;
        $current = [$ticket->area_id, $ticket->sub_area_id];

        if ($requirement === LocationRequirementEnum::Hidden) {
            return $current;
        }

        $areaId = array_key_exists('area_id', $location) ? ((int) $location['area_id'] ?: null) : $ticket->area_id;
        $subAreaId = array_key_exists('sub_area_id', $location) ? ((int) $location['sub_area_id'] ?: null) : $ticket->sub_area_id;

        // An unknown or inactive area is only accepted when it is unchanged.
        if ($areaId !== null && (int) $areaId !== (int) $ticket->area_id
            && ! Area::where('status', ActiveStatusEnum::ACTIVE)->whereKey($areaId)->exists()) {
            throw TicketWorkflowException::locationRequired();
        }

        $subAreas = $areaId ? SubArea::where('area_id', $areaId)->pluck('id') : collect();

        if ($subAreaId !== null && ! $subAreas->contains($subAreaId)) {
            throw TicketWorkflowException::locationRequired();
        }

        if ($requirement === LocationRequirementEnum::Required && ($areaId === null || ($subAreaId === null && $subAreas->isNotEmpty()))) {
            throw TicketWorkflowException::locationRequired();
        }

        return [$areaId, $subAreaId];
    }

    // ── Requester decisions ─────────────────────────────────────────────

    /**
     * Requester confirms the resolution: the cycle is sealed and the
     * ticket closes.
     */
    public function confirm(Ticket $ticket, User $actor, ?int $satisfaction = null, ?string $comment = null): Ticket
    {
        $this->ensureRequester($ticket, $actor);
        $this->ensureStatus($ticket, [TaskStatusEnum::RESOLVED]);

        if ($satisfaction !== null && ($satisfaction < 1 || $satisfaction > 5)) {
            throw TicketWorkflowException::notAllowed();
        }

        // A low score must say why (agreement §6).
        if ($satisfaction !== null && $satisfaction <= 2 && blank($comment)) {
            throw TicketWorkflowException::reasonRequired();
        }

        $rating = $satisfaction === null ? [] : [
            'satisfaction_score' => $satisfaction,
            'satisfaction_comment' => filled($comment) ? $comment : null,
            'rated_at' => CarbonImmutable::now(),
        ];

        return $this->close($ticket, $actor, null, $rating);
    }

    /**
     * "Çözülmedi": the same cycle carries on. The time spent waiting for the
     * requester is not charged; the outcome is decided again at the next
     * resolution (decision 16).
     */
    public function rejectResolution(Ticket $ticket, User $actor, string $reason): Ticket
    {
        $this->ensureRequester($ticket, $actor);
        $this->ensureStatus($ticket, [TaskStatusEnum::RESOLVED]);
        $this->ensureReason($reason);

        return DB::transaction(function () use ($ticket, $actor, $reason): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);

            $this->unpause($cycle, $now);
            $this->giveGrace($cycle, $now);
            $cycle->resolved_at = null;
            $cycle->worked_minutes = null;
            $cycle->resolution_rejections++;
            $cycle->save();

            $ticket->resolved_at = null;
            $ticket->auto_close_at = null;

            return $this->moveTo($ticket, TaskStatusEnum::IN_PROGRESS, $actor, $reason, $cycle, TeamTicketEventEnum::ResolutionRejected, ['note' => $reason]);
        });
    }

    /**
     * Close tickets nobody confirmed within the configured number of days.
     */
    public function autoClose(Ticket $ticket): Ticket
    {
        $this->ensureTeamTicket($ticket);
        $this->ensureStatus($ticket, [TaskStatusEnum::RESOLVED]);

        if ($ticket->auto_close_at === null || $ticket->auto_close_at->isFuture()) {
            throw TicketWorkflowException::notAllowed();
        }

        return $this->close($ticket, null, __('ui.workflow_auto_closed'));
    }

    /**
     * Requester reopens a closed ticket inside the reopen window. A new SLA
     * cycle starts and the ticket goes back to whoever resolved it.
     */
    public function reopen(Ticket $ticket, User $actor, string $reason): Ticket
    {
        $this->ensureRequester($ticket, $actor);
        $this->ensureStatus($ticket, [TaskStatusEnum::CLOSED]);
        $this->ensureReason($reason);

        if ($ticket->reopen_until === null || $ticket->reopen_until->isPast()) {
            throw TicketWorkflowException::reopenWindowClosed();
        }

        return DB::transaction(function () use ($ticket, $actor, $reason): Ticket {
            $now = CarbonImmutable::now();
            $previous = $this->cycle($ticket);
            $team = $previous->team;
            $resolver = $previous->assignments()->latest('started_at')->first()?->employee;

            $cycle = $this->startCycle($ticket, $team, $ticket->priority, $now, $previous->cycle_no + 1);

            $ticket->closed_at = null;
            $ticket->closed_by = null;
            $ticket->resolved_at = null;
            $ticket->reopen_until = null;
            $ticket->closure_reason = null;
            $ticket->reopened_at = $now;
            $ticket->reopened_by = $actor->id;
            $ticket->reopen_reason = mb_substr($reason, 0, 255);
            $ticket->employee_id = null;

            if ($resolver && $team->is_active && $this->canWorkInTeam($team, $resolver)) {
                $this->openAssignment($ticket, $cycle, $resolver, $actor, false, $now);
                $ticket->employee_id = $resolver->id;
                $ticket->assigned_at = $now;

                return $this->moveTo($ticket, TaskStatusEnum::ASSIGNED, $actor, $reason, $cycle, TeamTicketEventEnum::Reopened, ['note' => $reason]);
            }

            return $this->moveTo($ticket, TaskStatusEnum::OPEN, $actor, $reason, $cycle, TeamTicketEventEnum::Reopened, ['note' => $reason]);
        });
    }

    // ── Supervisor decisions ────────────────────────────────────────────

    /**
     * Requester may cancel until work starts; afterwards only the team
     * supervisor can. A cycle that had already breached keeps the flag so
     * reports can show "cancelled after breach" (decision 15).
     */
    public function cancel(Ticket $ticket, User $actor, string $reason): Ticket
    {
        if ($ticket->status === TaskStatusEnum::PENDING_APPROVAL) {
            return app(ApprovalService::class)->cancel($ticket, $actor, $reason);
        }

        $this->ensureTeamTicket($ticket);
        $this->ensureReason($reason);
        $this->ensureStatus($ticket, self::ACTIVE_STATUSES);

        $cycle = $this->cycle($ticket);
        $requesterMayCancel = $this->isRequester($ticket, $actor)
            && in_array($ticket->status, [TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED], true)
            && $cycle->responded_at === null;

        if (! $requesterMayCancel && ! $this->mayManage($ticket, $actor, DelegationService::CANCEL)) {
            throw TicketWorkflowException::notAllowed();
        }

        return $this->terminate($ticket, $actor, TaskStatusEnum::CANCELLED, SlaCycleOutcomeEnum::Cancelled, 'cancelled', $reason, TicketAssignment::END_CANCELLED, TeamTicketEventEnum::Cancelled,
            $requesterMayCancel ? null : $this->actingFor($ticket, $actor, DelegationService::CANCEL));
    }

    /**
     * Supervisor rejects a request before work starts (duplicate, out of
     * scope, invalid). Never counted in performance.
     */
    public function reject(Ticket $ticket, User $actor, RejectionReasonEnum $reason, ?string $note = null): Ticket
    {
        $this->ensureSupervisor($ticket, $actor, DelegationService::REJECT);
        $this->ensureStatus($ticket, [TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED]);

        return $this->terminate(
            $ticket,
            $actor,
            TaskStatusEnum::REJECTED,
            SlaCycleOutcomeEnum::Rejected,
            $reason->value,
            trim($reason->getLabel().' '.($note ?? '')),
            TicketAssignment::END_REJECTED,
            TeamTicketEventEnum::Rejected,
            $this->actingFor($ticket, $actor, DelegationService::REJECT),
        );
    }

    /**
     * Move a misrouted ticket to another team. The old cycle is closed as
     * "transferred" (charged to nobody) and the new team's clock starts now.
     */
    public function transfer(Ticket $ticket, Team $target, User $actor, string $reason): Ticket
    {
        $this->ensureSupervisor($ticket, $actor, DelegationService::TRANSFER);
        // On hold too: "it is not ours" is often found out while waiting.
        $this->ensureStatus($ticket, [TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD]);
        $this->ensureReason($reason);

        if (! $target->is_active || (int) $target->id === (int) $ticket->team_id) {
            throw TicketWorkflowException::inactiveTeam();
        }

        // Asked now: afterwards the request is on the other team.
        $onBehalfOf = $this->actingFor($ticket, $actor, DelegationService::TRANSFER);

        return DB::transaction(function () use ($ticket, $target, $actor, $reason, $onBehalfOf): Ticket {
            $now = CarbonImmutable::now();
            $old = $this->cycle($ticket);

            // The hold ends here: its time is not counted, as with "Devam Et".
            if ($ticket->status === TaskStatusEnum::ON_HOLD) {
                $paused = $this->unpause($old, $now);
                $ticket->hold_reason = null;
                $ticket->on_hold_since = null;
                $ticket->total_on_hold_minutes = (int) $ticket->total_on_hold_minutes + $paused;
            }

            // A deadline already missed stays on the old team and on whoever
            // held the ticket at the deadline; moving it must not erase it.
            $this->evaluateResolutionBreach($old, $now);
            $this->closeAssignment($ticket, $old, TicketAssignment::END_TRANSFERRED, $now);
            $old->outcome = $old->resolution_breached ? SlaCycleOutcomeEnum::Breached : SlaCycleOutcomeEnum::Transferred;
            $old->ended_at = $now;
            $this->closePause($old, $now);
            $old->paused_since = null;
            $old->pause_kind = null;
            $old->save();

            $cycle = $this->startCycle($ticket, $target, $ticket->priority, $now, $old->cycle_no + 1);

            // Topics belong to the request type: another type's list differs.
            if ((int) $target->ticket_type_id !== (int) $ticket->ticket_type_id) {
                $ticket->topic_id = null;
            }

            $ticket->team_id = $target->id;
            $ticket->ticket_type_id = $target->ticket_type_id;
            $ticket->employee_id = null;
            $ticket->assigned_at = null;

            // Which teams it moved between, then why: "Hareketler" shows it as a transfer.
            $teams = Team::query()->whereKey([$old->team_id, $target->id])->pluck('name', 'id');

            return $this->moveTo($ticket, TaskStatusEnum::OPEN, $actor, ($teams[$old->team_id] ?? '—').' → '.$target->name."\n".$reason, $cycle,
                TeamTicketEventEnum::Transferred, ['previous_team_id' => $old->team_id, 'note' => $reason], TicketStatusHistory::KIND_TRANSFER, $onBehalfOf);
        });
    }

    /**
     * The assignee left the company: the ticket goes back to the team pool
     * for the supervisor to hand on. A hold ends, the clock keeps running,
     * and a deadline missed while they held it stays on them; anything
     * after this moment is never charged to them.
     */
    public function returnToPool(Ticket $ticket, string $note, ?User $actor = null, string $endReason = TicketAssignment::END_LEFT, bool $notify = true, ?Employee $onBehalfOf = null): Ticket
    {
        $this->ensureTeamTicket($ticket);
        $this->ensureStatus($ticket, [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD]);

        return DB::transaction(function () use ($ticket, $note, $actor, $endReason, $notify, $onBehalfOf): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);

            $this->evaluateResolutionBreach($cycle, $now);
            $cycle->save();

            if ($ticket->status === TaskStatusEnum::ON_HOLD) {
                $paused = $this->unpause($cycle, $now);
                $ticket->hold_reason = null;
                $ticket->on_hold_since = null;
                $ticket->total_on_hold_minutes = (int) $ticket->total_on_hold_minutes + $paused;
            }

            $this->closeAssignment($ticket, $cycle, $endReason, $now);

            $ticket->employee_id = null;
            $ticket->assigned_at = null;

            return $this->moveTo($ticket, TaskStatusEnum::OPEN, $actor, $note, $cycle,
                $notify ? TeamTicketEventEnum::ReturnedToPool : null, ['note' => $note], TicketStatusHistory::KIND_POOL, $onBehalfOf);
        });
    }

    /**
     * The holder, or somebody managing the team, gives a request back to
     * the pool (e.g. leave): the holder's own time stops, the team's goes
     * on. Only work in hand: on hold or awaiting the requester nobody's
     * clock runs, so those stay as they are.
     */
    public function release(Ticket $ticket, User $actor, string $reason, bool $notify = true): Ticket
    {
        $this->ensureTeamTicket($ticket);
        $this->ensureReason($reason);
        $this->ensureStatus($ticket, [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS]);

        if (! $this->isAssignee($ticket, $actor) && ! $this->mayManage($ticket, $actor, DelegationService::ASSIGN)) {
            throw TicketWorkflowException::notAllowed();
        }

        return $this->returnToPool($ticket, $reason, $actor, TicketAssignment::END_RELEASED, $notify,
            $this->isAssignee($ticket, $actor) ? null : $this->actingFor($ticket, $actor, DelegationService::ASSIGN));
    }

    /**
     * Everything a person has in hand, handed to somebody else or back to
     * the pool in one go (leave). The person may give their own back to the
     * pool; handing to somebody needs the team's assign right. What cannot
     * be done is listed with the reason; the supervisors get one summary
     * instead of a notice per request.
     *
     * @return array{done: array<int, string>, skipped: array<string, string>}
     */
    public function handOverAll(Employee $from, User $actor, ?Employee $to, string $reason): array
    {
        $this->ensureReason($reason);

        $tickets = Ticket::query()
            ->whereNotNull('team_id')
            ->whereIn('employee_id', $from->personIds())
            ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD, TaskStatusEnum::RESOLVED])
            ->with('team')
            ->orderBy('id')
            ->get();

        $done = [];
        $skipped = [];
        $byTeam = [];

        foreach ($tickets as $ticket) {
            if (in_array($ticket->status, [TaskStatusEnum::ON_HOLD, TaskStatusEnum::RESOLVED], true)) {
                $skipped[$ticket->ticket_no] = __('ui.handover_skip_paused');

                continue;
            }

            try {
                if ($to !== null) {
                    $this->assign($ticket, $to, $actor, $reason);
                } else {
                    $this->release($ticket, $actor, $reason, notify: false);
                    $byTeam[$ticket->team_id][] = $ticket->ticket_no;
                }

                $done[] = $ticket->ticket_no;
            } catch (TicketWorkflowException $exception) {
                $skipped[$ticket->ticket_no] = match (true) {
                    $to !== null && ! $this->canWorkInTeam($ticket->team, $to) => __('ui.handover_skip_not_member', ['name' => $to->name, 'team' => $ticket->team->name]),
                    $to !== null && app(WorkCalendarService::class)->onLeaveToday($to) => __('ui.workflow_on_leave', ['name' => $to->name]),
                    default => __('ui.handover_skip_not_allowed'),
                };
            }
        }

        foreach ($byTeam as $teamId => $numbers) {
            $team = $tickets->firstWhere('team_id', $teamId)->team;
            $recipients = app(DelegationService::class)->supervisorRecipients($team)->reject(fn (User $user): bool => $user->is($actor));

            if ($recipients->isNotEmpty()) {
                Notification::make()
                    ->warning()
                    ->title(__('ui.handover_summary_title', ['name' => $from->name, 'count' => count($numbers)]))
                    ->body(__('ui.handover_summary_body', ['team' => $team->name, 'tickets' => implode(', ', $numbers), 'reason' => $reason]))
                    ->sendToDatabase($recipients);
            }
        }

        return ['done' => $done, 'skipped' => $skipped];
    }

    // ── Scheduler entry points ──────────────────────────────────────────

    /**
     * Flag a running cycle whose deadline passed. Returns true when this call
     * set the flag (so the caller notifies exactly once).
     */
    public function flagResolutionBreach(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        if (! $cycle->isOpen() || $cycle->isPaused() || $cycle->resolution_breached) {
            return false;
        }

        $flagged = $this->evaluateResolutionBreach($cycle, $now);

        if ($flagged) {
            $cycle->save();
            $this->mirror($cycle->ticket, $cycle);
        }

        return $flagged;
    }

    public function flagResponseBreach(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        if (! $cycle->isOpen() || $cycle->responded_at !== null || $cycle->response_breached
            || $now->lessThanOrEqualTo($cycle->response_due_at)) {
            return false;
        }

        $cycle->response_breached = true;
        $cycle->save();

        return true;
    }

    /**
     * Share of the resolution time already used (working time, pauses
     * excluded). 0.0 = just started, 1.0 = at the deadline.
     */
    public function elapsedRatio(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): float
    {
        $used = $this->usedWorkingMinutes($cycle, $now);

        return $cycle->targetMinutes() > 0 ? max(0.0, $used / $cycle->targetMinutes()) : 1.0;
    }

    /**
     * Working minutes of the resolution target still left (negative once
     * overdue). Pauses are excluded and the clock stands still while paused,
     * so this is what the assignee really has — not the wall-clock gap to
     * the deadline, which includes nights and weekends.
     */
    public function remainingWorkingMinutes(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): int
    {
        return $cycle->targetMinutes() - $this->usedWorkingMinutes($cycle, $now);
    }

    /**
     * Share of the SLA time after which a request is at risk (Sistem
     * Ayarları).
     */
    public function warningRatio(): float
    {
        return $this->settings->sla_warning_percent / 100;
    }

    /**
     * Working minutes of the first-response target still left (negative
     * once overdue).
     */
    public function remainingResponseMinutes(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): int
    {
        return $cycle->response_minutes
            - $this->calculator->workingMinutesBetween($cycle->started_at, $now ?? CarbonImmutable::now(), $cycle->clock());
    }

    private function usedWorkingMinutes(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): int
    {
        $until = $cycle->paused_since ?? ($now ?? CarbonImmutable::now());

        return max(0, $this->calculator->workingMinutesBetween($cycle->started_at, $until, $cycle->clock())
            - $cycle->paused_minutes);
    }

    /**
     * Works the deadlines of open requests out again on today's team
     * clocks (after HR's plans change). Only what is still ahead moves: a
     * deadline already missed stays missed. Pauses and the grace after
     * "Çözülmedi" are kept.
     *
     * @return int requests whose deadline moved
     */
    public function refreshDeadlines(): int
    {
        app(TeamClocks::class)->forget();
        $moved = 0;

        TicketSlaCycle::query()
            ->whereNull('ended_at')
            ->whereNull('outcome')
            ->whereHas('ticket', fn ($query) => $query->whereIn('status', [
                TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD,
            ]))
            ->with(['ticket', 'team', 'workCalendar'])
            ->get()
            ->filter(fn (TicketSlaCycle $cycle): bool => $cycle->ticket?->currentCycle?->id === $cycle->id)
            ->each(function (TicketSlaCycle $cycle) use (&$moved): void {
                $clock = $cycle->clock();

                if ($cycle->responded_at === null && ! $cycle->response_breached) {
                    $cycle->response_due_at = $this->calculator->addWorkingMinutes($cycle->started_at, $cycle->response_minutes, $clock);
                }

                if (! $cycle->resolution_breached) {
                    $cycle->resolution_due_at = $this->calculator->addWorkingMinutes(
                        $cycle->started_at,
                        $cycle->resolution_minutes + (int) $cycle->paused_minutes + (int) $cycle->grace_minutes,
                        $clock,
                    );
                }

                if ($cycle->isDirty(['response_due_at', 'resolution_due_at'])) {
                    $cycle->save();
                    $this->mirror($cycle->ticket, $cycle);
                    $moved++;
                }
            });

        return $moved;
    }

    // ── Internals ───────────────────────────────────────────────────────

    private function startCycle(Ticket $ticket, Team $team, TaskPriorityEnum $priority, CarbonImmutable $at, int $cycleNo): TicketSlaCycle
    {
        $team->loadMissing('slaPolicies', 'workCalendar');
        $policy = $team->slaPolicyFor($priority) ?? throw TicketWorkflowException::noSlaPolicy();
        $calendar = $team->workCalendar;
        $clock = $team->clock();

        return TicketSlaCycle::create([
            'ticket_id' => $ticket->id,
            'cycle_no' => $cycleNo,
            'team_id' => $team->id,
            'priority' => $priority,
            'response_minutes' => $policy->response_minutes,
            'resolution_minutes' => $policy->resolution_minutes,
            'success_threshold' => $policy->success_threshold,
            'work_calendar_id' => $calendar?->id,
            'started_at' => $at,
            'response_due_at' => $this->calculator->addWorkingMinutes($at, $policy->response_minutes, $clock),
            'resolution_due_at' => $this->calculator->addWorkingMinutes($at, $policy->resolution_minutes, $clock),
        ]);
    }

    private function handTo(Ticket $ticket, Employee $employee, User $actor, bool $selfAssigned, ?string $note = null): Ticket
    {
        return DB::transaction(function () use ($ticket, $employee, $actor, $selfAssigned, $note): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);
            $previous = $ticket->employee?->name;

            $this->closeAssignment($ticket, $cycle, TicketAssignment::END_REASSIGNED, $now);
            $this->openAssignment($ticket, $cycle, $employee, $actor, $selfAssigned, $now);

            $ticket->employee_id = $employee->id;
            $ticket->assigned_at = $now;

            $line = $previous ? "{$previous} → {$employee->name}" : $employee->name;

            return $this->moveTo($ticket, TaskStatusEnum::ASSIGNED, $actor, trim($line.($note ? "\n".$note : '')), $cycle,
                $selfAssigned ? null : TeamTicketEventEnum::Assigned, ['note' => $note],
                onBehalfOf: $selfAssigned ? null : $this->actingFor($ticket, $actor, DelegationService::ASSIGN));
        });
    }

    private function openAssignment(Ticket $ticket, TicketSlaCycle $cycle, Employee $employee, ?User $actor, bool $selfAssigned, CarbonImmutable $at): TicketAssignment
    {
        return TicketAssignment::create([
            'ticket_id' => $ticket->id,
            'ticket_sla_cycle_id' => $cycle->id,
            'employee_id' => $employee->id,
            'assigned_by' => $actor?->id,
            'self_assigned' => $selfAssigned,
            'started_at' => $at,
            'paused_minutes_at_start' => $cycle->paused_minutes,
        ]);
    }

    /**
     * Ends the open holding period and keeps the working time it took. Call
     * it while the cycle still knows it is paused.
     */
    private function closeAssignment(Ticket $ticket, TicketSlaCycle $cycle, string $reason, CarbonImmutable $at): void
    {
        $open = TicketAssignment::query()->where('ticket_id', $ticket->id)->whereNull('ended_at')->get();

        foreach ($open as $assignment) {
            $assignment->update([
                'used_minutes' => $this->heldMinutes($assignment, $cycle, $at),
                'ended_at' => $at,
                'end_reason' => $reason,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $rating  satisfaction columns for the cycle
     */
    private function close(Ticket $ticket, ?User $actor, ?string $note, array $rating = []): Ticket
    {
        return DB::transaction(function () use ($ticket, $actor, $note, $rating): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);
            $cycle->fill($rating);

            $this->closeAssignment($ticket, $cycle, TicketAssignment::END_CLOSED, $now);
            $this->closePause($cycle, $now);
            $cycle->paused_since = null;
            $cycle->pause_kind = null;
            $cycle->outcome = $cycle->resolution_breached ? SlaCycleOutcomeEnum::Breached : SlaCycleOutcomeEnum::OnTime;
            // Resolved before this was kept.
            $cycle->worked_minutes ??= $this->workedMinutes($cycle);
            $cycle->ended_at = $now;
            $cycle->save();

            $ticket->closed_at = $now;
            $ticket->closed_by = $actor?->id;
            $ticket->auto_close_at = null;
            $ticket->reopen_until = $now->addDays($this->settings->reopen_window_days);

            return $this->moveTo($ticket, TaskStatusEnum::CLOSED, $actor, $note, $cycle, TeamTicketEventEnum::Closed);
        });
    }

    private function terminate(
        Ticket $ticket,
        User $actor,
        TaskStatusEnum $status,
        SlaCycleOutcomeEnum $outcome,
        string $closureReason,
        string $note,
        string $assignmentEnd,
        TeamTicketEventEnum $event,
        ?Employee $onBehalfOf = null,
    ): Ticket {
        return DB::transaction(function () use ($ticket, $actor, $status, $outcome, $closureReason, $note, $assignmentEnd, $event, $onBehalfOf): Ticket {
            $now = CarbonImmutable::now();
            $cycle = $this->cycle($ticket);

            $this->evaluateResolutionBreach($cycle, $now);

            if ($cycle->pause_kind === TicketSlaCycle::PAUSE_HOLD) {
                $this->endHold($ticket, $cycle, $now);
            }

            $this->closeAssignment($ticket, $cycle, $assignmentEnd, $now);
            $this->closePause($cycle, $now);
            $cycle->paused_since = null;
            $cycle->pause_kind = null;
            $cycle->outcome = $outcome;
            $cycle->ended_at = $now;
            $cycle->save();

            $ticket->closed_at = $now;
            $ticket->closed_by = $actor->id;
            $ticket->closure_reason = $closureReason;
            $ticket->hold_reason = null;
            $ticket->on_hold_since = null;

            return $this->moveTo($ticket, $status, $actor, $note, $cycle, $event, ['note' => $note], onBehalfOf: $onBehalfOf);
        });
    }

    /**
     * Set the breach flag when the (unpaused) deadline has passed, and say
     * who carries it. Returns true only when this call set the flag.
     */
    private function evaluateResolutionBreach(TicketSlaCycle $cycle, CarbonImmutable $now): bool
    {
        if ($cycle->isPaused()) {
            return false;
        }

        if ($cycle->resolution_breached) {
            $this->attribute($cycle, $now);

            return false;
        }

        if ($now->lessThanOrEqualTo($cycle->resolution_due_at)) {
            return false;
        }

        $cycle->resolution_breached = true;
        $cycle->breached_at = $cycle->resolution_due_at;
        $this->attribute($cycle, $now);

        return true;
    }

    /**
     * Person: somebody held the request longer than the whole target.
     * Otherwise the team carries it: it changed hands, or reached the
     * person too late.
     */
    private function attribute(TicketSlaCycle $cycle, CarbonImmutable $now): void
    {
        $assignments = $cycle->assignments()->with('employee')->get();
        $late = $this->lateAssignments($cycle, $assignments, $now);

        $cycle->breach_attribution = match (true) {
            $late->isNotEmpty() => BreachAttributionEnum::Person,
            $assignments->unique(fn (TicketAssignment $assignment): string => $this->personKey($assignment))->count() > 1 => BreachAttributionEnum::Handover,
            default => BreachAttributionEnum::Dispatch,
        };
        $cycle->breach_employee_id = $late->last()?->employee_id;
    }

    /**
     * Keeps the owner of an already late, still open request up to date:
     * it starts as the team's and becomes the holder's once their own time
     * is used up.
     */
    public function refreshAttribution(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): void
    {
        if ($cycle->resolution_breached && $cycle->isOpen() && ! $cycle->isPaused()) {
            $this->attribute($cycle, $now ?? CarbonImmutable::now());
            $cycle->save();
        }
    }

    // ── Personal time ───────────────────────────────────────────────────

    /**
     * Working minutes this holding period took: from taking the request
     * over, without holds and without waiting for the requester.
     */
    public function heldMinutes(TicketAssignment $assignment, TicketSlaCycle $cycle, ?CarbonImmutable $now = null): int
    {
        if ($assignment->used_minutes !== null) {
            return $assignment->used_minutes;
        }

        $until = $assignment->ended_at ?? $cycle->paused_since ?? ($now ?? CarbonImmutable::now());
        $team = fn (): int => max(0, $this->calculator->workingMinutesBetween($assignment->started_at, $until, $cycle->clock())
            - max(0, $cycle->paused_minutes - $assignment->paused_minutes_at_start));

        // With HR's work calendar the person's own working hours count,
        // pauses taken out on the same hours. A cycle paused before pauses
        // were kept as periods stays on the team's rule.
        $person = $assignment->employee;
        $pauses = $cycle->pauses;

        if ($person === null || ($cycle->paused_minutes > 0 && $pauses->isEmpty())) {
            return $team();
        }

        $calendar = app(WorkCalendarService::class);
        $worked = $calendar->workMinutes($person, $assignment->started_at, $until, $cycle->workCalendar);

        if ($worked === null) {
            return $team();
        }

        $paused = $pauses->sum(function (TicketSlaPause $pause) use ($calendar, $person, $assignment, $until, $cycle): int {
            $start = $pause->started_at->max($assignment->started_at);
            $end = ($pause->ended_at ?? $until)->min($until);

            return $end->greaterThan($start) ? (int) $calendar->workMinutes($person, $start, $end, $cycle->workCalendar) : 0;
        });

        return max(0, $worked - $paused);
    }

    /**
     * Working minutes the team needed until it was resolved, without holds
     * and waiting for the requester. Null while it is not resolved.
     */
    public function workedMinutes(TicketSlaCycle $cycle): ?int
    {
        return $cycle->resolved_at === null ? null : max(0, $this->calculator
            ->workingMinutesBetween($cycle->started_at, $cycle->resolved_at, $cycle->clock()) - $cycle->paused_minutes);
    }

    /**
     * Everybody who held the request in this cycle longer, in total, than
     * its resolution target. Giving it away and taking it back adds up.
     *
     * @return Collection<int, Employee>
     */
    public function latePeople(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): Collection
    {
        return $this->lateAssignments($cycle, $cycle->assignments, $now ?? CarbonImmutable::now())
            ->map(fn (TicketAssignment $assignment): ?Employee => $assignment->employee)
            ->filter()
            ->values();
    }

    /**
     * Working minutes the current holder still has of their own (negative
     * once they are late). Null when nobody holds the request.
     */
    public function personalMinutesLeft(TicketSlaCycle $cycle, ?CarbonImmutable $now = null): ?int
    {
        $assignments = $cycle->assignments;
        $current = $assignments->whereNull('ended_at')->last();

        if ($current === null) {
            return null;
        }

        return $cycle->targetMinutes() - $assignments
            ->filter(fn (TicketAssignment $assignment): bool => $this->personKey($assignment) === $this->personKey($current))
            ->sum(fn (TicketAssignment $assignment): int => $this->heldMinutes($assignment, $cycle, $now));
    }

    /**
     * The last holding period of each late person.
     *
     * @param  Collection<int, TicketAssignment>  $assignments
     * @return Collection<int, TicketAssignment>
     */
    private function lateAssignments(TicketSlaCycle $cycle, Collection $assignments, CarbonImmutable $now): Collection
    {
        return $assignments
            ->groupBy(fn (TicketAssignment $assignment): string => $this->personKey($assignment))
            ->filter(fn (Collection $held): bool => $held->sum(fn (TicketAssignment $assignment): int => $this->heldMinutes($assignment, $cycle, $now)) > $cycle->targetMinutes())
            ->map(fn (Collection $held): TicketAssignment => $held->sortBy('started_at')->last())
            ->sortBy('started_at')
            ->values()
            ->toBase();
    }

    private function personKey(TicketAssignment $assignment): string
    {
        return $assignment->employee?->personKey() ?? 'id:'.$assignment->employee_id;
    }

    /**
     * After "Çözülmedi" the holder gets at least the agreed share of the
     * target to finish: a request resolved in its last minutes would
     * otherwise be late before anyone can look at it again.
     */
    private function giveGrace(TicketSlaCycle $cycle, CarbonImmutable $now): void
    {
        $least = (int) ceil($cycle->resolution_minutes * $this->settings->resolution_grace_percent / 100);
        $left = $cycle->resolution_breached
            ? $this->personalMinutesLeft($cycle->load('assignments.employee'), $now)
            : $this->remainingWorkingMinutes($cycle, $now);

        // Already late on their own time: nothing to protect.
        if ($left === null || $left < 0 || $left >= $least) {
            return;
        }

        $extra = $least - $left;
        $cycle->grace_minutes += $extra;

        if (! $cycle->resolution_breached) {
            $cycle->resolution_due_at = $this->calculator->addWorkingMinutes($cycle->resolution_due_at, $extra, $cycle->clock());
        }
    }

    private function pause(TicketSlaCycle $cycle, string $kind, CarbonImmutable $at): void
    {
        $cycle->paused_since = $at;
        $cycle->pause_kind = $kind;
        $cycle->save();

        // Kept as a period too: a person's time is counted on their own hours.
        $cycle->pauses()->create(['kind' => $kind, 'started_at' => $at]);
    }

    private function closePause(TicketSlaCycle $cycle, CarbonImmutable $at): void
    {
        $cycle->pauses()->whereNull('ended_at')->update(['ended_at' => $at]);
    }

    /**
     * Resume the clock and push the deadlines back by the paused working
     * time. Returns the paused working minutes.
     */
    private function endHold(Ticket $ticket, TicketSlaCycle $cycle, CarbonImmutable $at): void
    {
        $hold = TicketHold::query()->where('ticket_id', $ticket->id)->open()->latest('id')->first();

        $hold?->update([
            'ended_at' => $at,
            'working_minutes' => $this->calculator->workingMinutesBetween($hold->started_at, $at, $cycle->clock()),
        ]);
    }

    /**
     * Working minutes an open hold has lasted so far.
     */
    public function holdWorkingMinutes(TicketHold $hold, ?CarbonImmutable $now = null): int
    {
        return $this->calculator->workingMinutesBetween($hold->started_at, $now ?? CarbonImmutable::now(), $hold->team?->clock());
    }

    private function unpause(TicketSlaCycle $cycle, CarbonImmutable $at): int
    {
        if ($cycle->paused_since === null) {
            return 0;
        }

        $calendar = $cycle->clock();
        $minutes = $this->calculator->workingMinutesBetween($cycle->paused_since, $at, $calendar);
        $this->closePause($cycle, $at);

        if ($cycle->pause_kind === TicketSlaCycle::PAUSE_HOLD) {
            $this->endHold($cycle->ticket, $cycle, $at);
        }

        if ($minutes > 0) {
            $cycle->paused_minutes += $minutes;
            $cycle->resolution_due_at = $this->calculator->addWorkingMinutes($cycle->resolution_due_at, $minutes, $calendar);

            if ($cycle->responded_at === null) {
                $cycle->response_due_at = $this->calculator->addWorkingMinutes($cycle->response_due_at, $minutes, $calendar);
            }
        }

        $cycle->paused_since = null;
        $cycle->pause_kind = null;
        $cycle->save();

        return $minutes;
    }

    /**
     * @param  array<string, mixed>  $context  passed to TeamTicketNotifier
     * @param  ?Employee  $onBehalfOf  only for a step taken with a delegated right
     */
    private function moveTo(
        Ticket $ticket,
        TaskStatusEnum $to,
        ?User $actor,
        ?string $note,
        TicketSlaCycle $cycle,
        ?TeamTicketEventEnum $event = null,
        array $context = [],
        ?string $kind = null,
        ?Employee $onBehalfOf = null,
    ): Ticket {
        $from = $ticket->status;
        $ticket->status = $to;
        $this->mirror($ticket, $cycle, save: false);
        $ticket->save();

        TicketStatusHistory::create([
            'ticket_id' => $ticket->id,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'changed_by' => $actor?->id,
            'on_behalf_of_employee_id' => $onBehalfOf?->id,
            'note' => $note,
            'kind' => $kind,
        ]);

        $fresh = $ticket->fresh();

        if ($event !== null) {
            // Only after the transaction commits: a rolled-back step must
            // never notify anyone.
            DB::afterCommit(fn () => $this->notifier->dispatch($event, $fresh, $actor, $context));
        }

        return $fresh;
    }

    /**
     * Copy the current cycle's headline SLA state onto the ticket so the
     * existing list badges, filters and tabs keep working.
     */
    private function mirror(Ticket $ticket, TicketSlaCycle $cycle, bool $save = true): void
    {
        $ticket->sla_deadline = $cycle->resolution_due_at;
        $ticket->sla_breached = $cycle->resolution_breached;

        if ($save) {
            $ticket->save();
        }
    }

    private function cycle(Ticket $ticket): TicketSlaCycle
    {
        $cycle = $ticket->currentCycle()->with('team.slaPolicies', 'workCalendar')->first();

        if ($cycle === null) {
            throw TicketWorkflowException::notAllowed();
        }

        return $cycle;
    }

    // ── Guards ──────────────────────────────────────────────────────────

    private function ensureTeamTicket(Ticket $ticket): void
    {
        if (! $ticket->usesTeamWorkflow()) {
            throw TicketWorkflowException::notAllowed();
        }
    }

    /**
     * @param  array<int, TaskStatusEnum>  $allowed
     */
    private function ensureStatus(Ticket $ticket, array $allowed): void
    {
        $this->ensureTeamTicket($ticket);

        if (! in_array($ticket->status, $allowed, true)) {
            throw TicketWorkflowException::wrongStatus($ticket->status);
        }
    }

    private function ensureReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw TicketWorkflowException::reasonRequired();
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function ensureRequiredCustomFields(Team $team, array $values): void
    {
        foreach ($team->ticketType->form_fields ?? [] as $field) {
            if (! empty($field['required']) && blank($values[$field['key']] ?? null)) {
                throw TicketWorkflowException::missingField($field['label']);
            }
        }
    }

    private function ensureSupervisor(Ticket $ticket, User $actor, string $right): void
    {
        $this->ensureTeamTicket($ticket);

        if (! $this->mayManage($ticket, $actor, $right)) {
            throw TicketWorkflowException::notAllowed();
        }
    }

    private function ensureAssignee(Ticket $ticket, User $actor): void
    {
        $this->ensureTeamTicket($ticket);

        if (! $this->isAssignee($ticket, $actor) && ! $actor->hasRole('super_admin')) {
            throw TicketWorkflowException::notAllowed();
        }
    }

    private function ensureAssigneeOrSupervisor(Ticket $ticket, User $actor, string $right): void
    {
        $this->ensureTeamTicket($ticket);

        if (! $this->isAssignee($ticket, $actor) && ! $this->mayManage($ticket, $actor, $right)) {
            throw TicketWorkflowException::notAllowed();
        }
    }

    private function ensureRequester(Ticket $ticket, User $actor): void
    {
        $this->ensureTeamTicket($ticket);

        if (! $this->isRequester($ticket, $actor) && ! $actor->hasRole('super_admin')) {
            throw TicketWorkflowException::notAllowed();
        }
    }

    private function ensureCanWorkInTeam(Team $team, Employee $employee): void
    {
        if (! $this->canWorkInTeam($team, $employee)) {
            throw TicketWorkflowException::notTeamMember();
        }
    }

    public function canWorkInTeam(Team $team, Employee $employee): bool
    {
        $ids = $employee->personIds();

        return in_array((int) $team->supervisor_employee_id, $ids, true)
            || $team->members()->whereKey($ids)->exists();
    }

    /**
     * The supervisor, an administrator, or a delegate holding the right on
     * the ticket's team (DelegationService).
     */
    public function mayManage(Ticket $ticket, User $user, string $right): bool
    {
        return $ticket->team !== null && app(DelegationService::class)->may($user, $ticket->team, $right);
    }

    /**
     * The supervisor whose right the user borrows for this step; null when
     * they may do it themselves.
     */
    private function actingFor(Ticket $ticket, User $user, string $right): ?Employee
    {
        return $ticket->team === null ? null : app(DelegationService::class)->actingFor($user, $ticket->team, $right);
    }

    /**
     * Supervisor, administrator or a delegate with any right on the team:
     * follows the team's requests.
     */
    public function managesTeam(Ticket $ticket, User $user): bool
    {
        return $ticket->team !== null && app(DelegationService::class)->managesTeam($user, $ticket->team);
    }

    /**
     * SLA and exemption matters stay inside the team: its supervisor and
     * delegates, its members, the assignee, exemption approvers and people
     * who see every request. Not the requester or CC people as such.
     */
    public function seesTeamInternals(Ticket $ticket, User $user): bool
    {
        return $user->hasRole('super_admin')
            || $user->can('ticket.view.all')
            || $user->can(SlaExemptionService::PERMISSION_APPROVE)
            || $this->isAssignee($ticket, $user)
            || $this->managesTeam($ticket, $user)
            || ($ticket->team !== null && $user->employee !== null && $this->canWorkInTeam($ticket->team, $user->employee))
            || app(DelegationService::class)->approvalGrantors($user)->isNotEmpty();
    }

    public function isSupervisor(Ticket $ticket, User $user): bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        return in_array((int) $ticket->team?->supervisor_employee_id, $user->employeeIds(), true);
    }

    public function isAssignee(Ticket $ticket, User $user): bool
    {
        return $ticket->employee_id !== null && in_array((int) $ticket->employee_id, $user->employeeIds(), true);
    }

    public function isRequester(Ticket $ticket, User $user): bool
    {
        return (int) $ticket->created_by === (int) $user->id;
    }
}

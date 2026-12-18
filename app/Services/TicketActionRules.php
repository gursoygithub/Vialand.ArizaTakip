<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketSlaCycle;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Which steps a user may take on a request right now. The panel's buttons
 * and the mobile API both ask here, so they can never differ; the
 * workflow services re-check every step when it is carried out.
 */
class TicketActionRules
{
    public const SELF_ASSIGN = 'self_assign';

    public const ASSIGN = 'assign';

    public const START_WORK = 'start_work';

    public const HOLD = 'hold';

    public const RESUME = 'resume';

    public const RESOLVE = 'resolve';

    public const CONFIRM = 'confirm';

    public const REJECT_RESOLUTION = 'reject_resolution';

    public const REOPEN = 'reopen';

    public const COMMENT = 'comment';

    public const TRANSFER = 'transfer';

    public const REJECT = 'reject';

    public const REQUEST_EXEMPTION = 'request_exemption';

    public const CANCEL = 'cancel';

    public const ADD_WATCHERS = 'add_watchers';

    public const REMOVE_WATCHER = 'remove_watcher';

    public const RELEASE = 'release';

    public const APPROVE = 'approve';

    public const DECLINE_APPROVAL = 'decline_approval';

    public const OVERRIDE_APPROVAL = 'override_approval';

    // Correct one's own note for a short while. Not a step of the request,
    // so never in "actions": history[].can_edit says which note.
    public const EDIT_NOTE = 'edit_note';

    public const ALL = [
        self::SELF_ASSIGN, self::ASSIGN, self::START_WORK, self::HOLD, self::RESUME, self::RESOLVE,
        self::CONFIRM, self::REJECT_RESOLUTION, self::REOPEN, self::COMMENT, self::TRANSFER,
        self::REJECT, self::REQUEST_EXEMPTION, self::CANCEL, self::ADD_WATCHERS, self::REMOVE_WATCHER,
        self::RELEASE, self::APPROVE, self::DECLINE_APPROVAL, self::OVERRIDE_APPROVAL,
    ];

    /**
     * The steps the mobile app knew before 17.12.2026. Until the app says it
     * knows the newer ones (header X-Client-Features: steps-v2), only these
     * are offered to it, so an app that was not updated never meets a step
     * it cannot show.
     */
    public const LEGACY = [
        self::SELF_ASSIGN, self::ASSIGN, self::START_WORK, self::HOLD, self::RESUME, self::RESOLVE,
        self::CONFIRM, self::REJECT_RESOLUTION, self::REOPEN, self::COMMENT, self::TRANSFER,
        self::REJECT, self::REQUEST_EXEMPTION, self::CANCEL,
    ];

    public const CLIENT_FEATURE_STEPS_V2 = 'steps-v2';

    public function __construct(
        private TicketWorkflowService $workflow,
        private SlaExemptionService $exemptions,
    ) {}

    /**
     * Every step the user may take on the ticket now.
     *
     * @return array<int, string>
     */
    public function available(Ticket $ticket, User $user): array
    {
        return array_values(array_filter(self::ALL, fn (string $action): bool => $this->allows($action, $ticket, $user)));
    }

    public function allows(string $action, Ticket $ticket, User $user): bool
    {
        if (! $ticket->usesTeamWorkflow()) {
            return false;
        }

        return match ($action) {
            self::SELF_ASSIGN => $this->is($ticket, TaskStatusEnum::OPEN)
                && $ticket->team?->allow_self_assign
                && ($employee = $user->employee) !== null
                && $this->workflow->canWorkInTeam($ticket->team, $employee),
            self::ASSIGN => $this->workflow->mayManage($ticket, $user, DelegationService::ASSIGN)
                && $this->is($ticket, TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS),
            self::TRANSFER => $this->workflow->mayManage($ticket, $user, DelegationService::TRANSFER)
                && $this->is($ticket, TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD),
            self::START_WORK => $this->workflow->isAssignee($ticket, $user) && $this->is($ticket, TaskStatusEnum::ASSIGNED),
            self::HOLD, self::RESOLVE => $this->workflow->isAssignee($ticket, $user) && $this->is($ticket, TaskStatusEnum::IN_PROGRESS),
            self::RESUME => ($this->workflow->isAssignee($ticket, $user) || $this->workflow->mayManage($ticket, $user, DelegationService::ASSIGN))
                && $this->is($ticket, TaskStatusEnum::ON_HOLD),
            self::CONFIRM, self::REJECT_RESOLUTION => $this->workflow->isRequester($ticket, $user) && $this->is($ticket, TaskStatusEnum::RESOLVED),
            self::REOPEN => $this->workflow->isRequester($ticket, $user) && $this->is($ticket, TaskStatusEnum::CLOSED)
                && $ticket->reopen_until?->isFuture(),
            self::COMMENT, self::EDIT_NOTE => $this->acceptsNotes($ticket)
                && ($this->workflow->isRequester($ticket, $user) || $this->workflow->isAssignee($ticket, $user)
                    || ($ticket->status !== TaskStatusEnum::PENDING_APPROVAL && $this->workflow->managesTeam($ticket, $user))
                    || $ticket->isWatchedBy($user) || app(ApprovalService::class)->decision($ticket, $user) !== null),
            self::APPROVE, self::DECLINE_APPROVAL => app(ApprovalService::class)->decision($ticket, $user) !== null,
            self::OVERRIDE_APPROVAL => app(ApprovalService::class)->mayOverride($ticket, $user),
            self::REJECT => $this->workflow->mayManage($ticket, $user, DelegationService::REJECT) && $this->is($ticket, TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED),
            self::REQUEST_EXEMPTION => ($cycle = $this->cycle($ticket)) !== null && $this->exemptions->canRequest($cycle, $user),
            self::CANCEL => $this->canCancel($ticket, $user),
            self::ADD_WATCHERS => $this->workflow->canEditWatchers($ticket, $user),
            self::RELEASE => $this->is($ticket, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS)
                && ($this->workflow->isAssignee($ticket, $user) || $this->workflow->mayManage($ticket, $user, DelegationService::ASSIGN)),
            self::REMOVE_WATCHER => $this->workflow->canEditWatchers($ticket, $user) && $ticket->watchers()->exists(),
            default => false,
        };
    }

    /**
     * Who the ticket can be handed to: the team's supervisor and members,
     * active, one record per person, never the current holder, nobody on a
     * whole day of leave.
     *
     * @return Collection<int, Employee>
     */
    public function assignableEmployees(Ticket $ticket): Collection
    {
        $team = $ticket->team()->with(['members.company', 'supervisor.company'])->first();
        $holderIds = $ticket->employee?->personIds() ?? [];

        if ($team === null) {
            return collect();
        }

        return $team->members
            ->push($team->supervisor)
            ->filter(fn (?Employee $employee): bool => $employee !== null
                && $employee->status === ActiveStatusEnum::ACTIVE
                && ! in_array((int) $employee->id, $holderIds, true)
                // On a whole day of leave: cannot be given work (assign()).
                && ! app(WorkCalendarService::class)->onLeaveToday($employee))
            ->unique(fn (Employee $employee): string => filled($employee->tc_no) ? $employee->tc_no : 'id:'.$employee->id)
            ->sortBy('name')
            ->values();
    }

    /**
     * "Ad (Şirket)", marked when the person is on leave or off shift now
     * (HR's work calendar) or never signed in (panel or app): work given to
     * them waits, while the team's clock runs.
     */
    public static function assigneeLabel(Employee $employee): string
    {
        $label = TeamResource::employeeLabel($employee);

        // From HR's work calendar: whether the person is at work now.
        $calendar = app(WorkCalendarService::class);
        $label .= match (true) {
            $calendar->onLeaveToday($employee) => ' · '.__('ui.availability_leave_day'),
            default => match ($calendar->statusAt($employee)) {
                WorkCalendarService::LEAVE => ' · '.__('ui.availability_leave'),
                WorkCalendarService::OFF => ' · '.__('ui.availability_off')
                    .(($next = $calendar->nextShiftLabel($employee)) !== null ? ' · '.$next : ''),
                default => '',
            },
        };

        return $employee->panelUser() === null ? $label.' ⚠ '.__('ui.never_signed_in') : $label;
    }

    /**
     * Teams the ticket can be moved to: every other active team.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Team>
     */
    public function transferTeams(Ticket $ticket): \Illuminate\Database\Eloquent\Collection
    {
        return Team::query()->active()->whereKeyNot($ticket->team_id)->with('ticketType')->orderBy('name')->get();
    }

    /**
     * Notes end with the request: not on cancelled or rejected ones, and on
     * closed ones only while they can still be reopened.
     */
    private function acceptsNotes(Ticket $ticket): bool
    {
        return match ($ticket->status) {
            TaskStatusEnum::CANCELLED, TaskStatusEnum::REJECTED => false,
            TaskStatusEnum::CLOSED => (bool) $ticket->reopen_until?->isFuture(),
            default => true,
        };
    }

    private function canCancel(Ticket $ticket, User $user): bool
    {
        if ($ticket->status === TaskStatusEnum::PENDING_APPROVAL) {
            return $this->workflow->isRequester($ticket, $user) || $user->hasRole('super_admin');
        }

        if (! $this->is($ticket, TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD)) {
            return false;
        }

        if ($this->workflow->mayManage($ticket, $user, DelegationService::CANCEL)) {
            return true;
        }

        return $this->workflow->isRequester($ticket, $user)
            && $this->is($ticket, TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED)
            && $this->cycle($ticket)?->responded_at === null;
    }

    private function cycle(Ticket $ticket): ?TicketSlaCycle
    {
        return $ticket->currentCycle()->with('team')->first();
    }

    private function is(Ticket $ticket, TaskStatusEnum ...$statuses): bool
    {
        return in_array($ticket->status, $statuses, true);
    }
}

<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Models\Employee;
use App\Models\SlaExemption;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketHold;
use App\Models\TicketSlaCycle;
use App\Models\User;
use App\Notifications\TeamTicketNotification;
use App\Support\MobilePush;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;

/**
 * The team-ticket notification matrix (agreement §8) in one place.
 *
 * Rules:
 *  - "Action" notices (the person must do something) cannot be switched off:
 *    they ignore personal preferences and ticket mutes.
 *  - "Info" notices respect the `ticket_participant` bell preference and
 *    per-ticket mutes, and never send mail.
 *  - The person who performed the action is not notified (except the
 *    requester's confirmation when a ticket is opened).
 *  - Each person gets at most one notice per event (strongest role wins).
 *  - Push (FCM) goes only with action notices that the matrix marks as push.
 *  - A matrix row may name a preference type (4th element): the person can
 *    then switch its bell and mail off on "Bildirim Tercihlerim" (e.g. the
 *    supervisor's hold notices).
 *  - Whoever must hear by mail but never signed in has no account, bell or
 *    phone yet: the supervisor, their delegate or the assignee then gets
 *    the mail at the address HR holds.
 */
class TeamTicketNotifier
{
    public const PERMISSION_ESCALATION = 'ticket.sla.escalation';

    private const INFO_PREFERENCE = 'ticket_participant';

    public const PREFERENCE_TEAM_HOLD = 'team_hold';

    public const PREFERENCE_TEAM_HOLD_OVERDUE = 'team_hold_overdue';

    public function __construct(private FcmService $fcm, private DelegationService $delegations, private AccountAccess $access) {}

    /**
     * @param  array<string, mixed>  $context  hold_reason, previous_team_id, note
     */
    public function dispatch(TeamTicketEventEnum $event, Ticket $ticket, ?User $actor, array $context = []): void
    {
        $ticket->loadMissing(['team.supervisor', 'ticketType', 'employee', 'createdBy']);

        $requester = $ticket->createdBy;
        $assignee = $this->userOf($ticket->employee);
        // The supervisor and/or whoever manages the team for them.
        // $critical: breaches reach the supervisor even when a delegation
        // keeps the other notices for the delegate only.
        $supervisor = fn (string $level, bool $push, ?string $preference = null, bool $critical = false): array => $this->delegations
            ->supervisorPeople($ticket->team, $critical)
            ->map(fn (Employee $person): array => [$this->userOf($person) ?? $person, $level, $push, $preference])
            ->all();
        // The assignee, or their HR record while they have no account.
        $holder = $assignee ?? $ticket->employee;

        $plan = match ($event) {
            TeamTicketEventEnum::Opened => [
                ...$supervisor('action', true),
                // After an approval the requester hears "onaylandı" instead.
                ...(empty($context['approved']) ? [[$requester, 'info', false]] : []),
            ],
            TeamTicketEventEnum::ApprovalRequested, TeamTicketEventEnum::ApprovalReminder => collect($context['recipients'] ?? [])
                ->map(fn (User $user): array => [$user, 'action', true])
                ->all(),
            TeamTicketEventEnum::ApprovalOverridden => collect($context['recipients'] ?? [])
                ->map(fn (User $user): array => [$user, 'important', true])
                ->all(),
            TeamTicketEventEnum::ApprovalApproved => [
                [$requester, 'important', true],
            ],
            TeamTicketEventEnum::ApprovalDeclined => [
                [$requester, 'important', true],
            ],
            TeamTicketEventEnum::Assigned => [
                [$holder, 'action', true],
                [$requester, 'info', false],
            ],
            TeamTicketEventEnum::Started => [
                [$requester, 'info', false],
            ],
            TeamTicketEventEnum::Held => [
                ($context['hold_reason'] ?? null)?->waits_for_requester
                    ? [$requester, 'action', true]
                    : [$requester, 'info', false],
                ...$supervisor('important', false, self::PREFERENCE_TEAM_HOLD),
            ],
            TeamTicketEventEnum::HoldOverdue => [
                ...$supervisor('important', false, self::PREFERENCE_TEAM_HOLD_OVERDUE),
            ],
            TeamTicketEventEnum::Resolved => [
                [$requester, 'action', true],
            ],
            TeamTicketEventEnum::ResolutionRejected => [
                [$holder, 'action', true],
                ...$supervisor('info', false),
            ],
            TeamTicketEventEnum::Closed => [
                [$assignee, 'info', false],
            ],
            TeamTicketEventEnum::Reopened => [
                ...($assignee ? [[$assignee, 'action', true]] : [[$holder, 'action', true], ...$supervisor('action', true)]),
                ...$supervisor('info', false),
            ],
            TeamTicketEventEnum::Transferred => [
                ...$supervisor('action', true),
                ...$this->delegations->supervisorRecipients(Team::find($context['previous_team_id'] ?? null))
                    ->map(fn (User $user): array => [$user, 'info', false])->all(),
                [$requester, 'info', false],
            ],
            TeamTicketEventEnum::ReturnedToPool => $supervisor('action', true),
            TeamTicketEventEnum::Rejected, TeamTicketEventEnum::Cancelled => [
                [$requester, 'important', true],
                [$assignee, 'info', false],
                // Withdrawn while waiting: those asked to approve hear it is over.
                ...collect($context['approvers'] ?? [])
                    ->map(fn (User $user): array => [$user, 'important', false, null, TeamTicketEventEnum::AUDIENCE_APPROVER])
                    ->all(),
            ],
            TeamTicketEventEnum::ResponseWarning => $assignee
                ? [[$assignee, 'bell', true]]
                : [...$supervisor('bell', true), ...$this->poolRows($ticket)],
            TeamTicketEventEnum::ResponseBreached => [
                [$assignee, 'bell', true],
                ...$supervisor('bell', true, critical: true),
                ...($assignee ? [] : $this->poolRows($ticket)),
            ],
            TeamTicketEventEnum::SlaWarning => $assignee
                ? [[$assignee, 'important', true]]
                : [[$holder, 'important', true], ...$supervisor('important', true), ...$this->poolRows($ticket)],
            TeamTicketEventEnum::SlaBreached => [
                [$holder, 'important', true],
                ...$supervisor('important', true, critical: true),
                ...($assignee ? [] : $this->poolRows($ticket)),
            ],
            TeamTicketEventEnum::SlaEscalated => $this->escalationRecipients()
                ->map(fn (User $user): array => [$user, 'important', true])
                ->all(),
            TeamTicketEventEnum::ExemptionRequested => collect($context['recipients'] ?? [])
                ->map(fn (User $user): array => [$user, 'important', false])
                ->all(),
            TeamTicketEventEnum::ExemptionDecided => [
                [$context['requester'] ?? null, 'important', false],
            ],
            TeamTicketEventEnum::RequesterReplied => [
                [$holder, 'action', true],
            ],
            TeamTicketEventEnum::WatcherAdded => collect($context['recipients'] ?? [])
                ->map(fn (User $user): array => [$user, 'important', true, null, TeamTicketEventEnum::AUDIENCE_WATCHER])
                ->all(),
        };

        // The requester reads their own words ("Talebiniz alındı").
        $plan = array_map(fn (array $row): array => isset($row[4]) || $row[0] === null || $row[0] !== $requester
            ? $row
            : [$row[0], $row[1], $row[2], $row[3] ?? null, TeamTicketEventEnum::AUDIENCE_REQUESTER], $plan);

        $watcherLevel = $this->watcherLevel($event);
        $watchers = $watcherLevel ? $ticket->watchers()->get() : collect();

        foreach ($watchers as $watcher) {
            if ($account = $watcher->panelUser()) {
                $plan[] = [$account, $watcherLevel, false, null, TeamTicketEventEnum::AUDIENCE_WATCHER];
            }
        }

        // The requester's "talebiniz alındı" confirmation is the one notice
        // that goes to the person who performed the action.
        $excludeActor = $event !== TeamTicketEventEnum::Opened;

        $this->deliver($event, $ticket, $actor, $plan, $context['note'] ?? null, $excludeActor);
        $mailed = $this->mailTeamWithoutAccount($event, $ticket, $actor, $plan, $context['note'] ?? null);

        if (in_array($event, [TeamTicketEventEnum::ApprovalRequested, TeamTicketEventEnum::ApprovalReminder], true)) {
            $this->mailWatchersWithoutAccount($event, $ticket, $actor, collect($context['unregistered'] ?? []), $context['note'] ?? null);
        } elseif ($event === TeamTicketEventEnum::WatcherAdded) {
            $this->mailWatchersWithoutAccount($event, $ticket, $actor, collect($context['added'] ?? []), $context['note'] ?? null);
        } elseif ($watcherLevel !== 'info') {
            $this->mailWatchersWithoutAccount($event, $ticket, $actor, $watchers->reject(fn (Employee $watcher): bool => in_array(mb_strtolower((string) $watcher->email), $mailed, true)), $context['note'] ?? null);
        }
    }

    /**
     * People of the team who never signed in hear the steps that would
     * have been mailed to their account.
     *
     * @param  array<int, array{0: User|Employee|null, 1: string}>  $plan
     * @return array<int, string> addresses written to
     */
    private function mailTeamWithoutAccount(TeamTicketEventEnum $event, Ticket $ticket, ?User $actor, array $plan, ?string $note): array
    {
        $actorName = $actor?->employee?->name ?? $actor?->name;

        return collect($plan)
            ->filter(fn (array $row): bool => $row[0] instanceof Employee && in_array($row[1], ['important', 'action'], true))
            ->map(fn (array $row): Employee => $row[0])
            ->unique(fn (Employee $person): string => mb_strtolower((string) $person->email))
            ->filter(fn (Employee $person): bool => $person->reachableByMailOnly())
            ->each(fn (Employee $person) => Notification::route('mail', $person->email)
                ->notify(new TeamTicketNotification($ticket, $event, ['mail'], $actorName, $note)))
            ->map(fn (Employee $person): string => mb_strtolower((string) $person->email))
            ->values()
            ->all();
    }

    /**
     * CC people hear about the opening and the outcome by mail; the steps in
     * between only ring their bell. SLA and exemption matters stay inside
     * the team.
     */
    private function watcherLevel(TeamTicketEventEnum $event): ?string
    {
        return match ($event) {
            TeamTicketEventEnum::Opened,
            TeamTicketEventEnum::ApprovalDeclined,
            TeamTicketEventEnum::Resolved,
            TeamTicketEventEnum::Rejected,
            TeamTicketEventEnum::Cancelled => 'important',
            TeamTicketEventEnum::Assigned,
            TeamTicketEventEnum::Started,
            TeamTicketEventEnum::Held,
            TeamTicketEventEnum::ResolutionRejected,
            TeamTicketEventEnum::Closed,
            TeamTicketEventEnum::Reopened,
            TeamTicketEventEnum::Transferred => 'info',
            default => null,
        };
    }

    /**
     * A CC person who never logged in has no account yet, so no bell — the
     * important steps still reach them by mail.
     *
     * @param  Collection<int, Employee>  $watchers
     */
    private function mailWatchersWithoutAccount(TeamTicketEventEnum $event, Ticket $ticket, ?User $actor, Collection $watchers, ?string $note): void
    {
        $actorName = $actor?->employee?->name ?? $actor?->name;

        $watchers
            ->filter(fn (Employee $watcher): bool => $watcher->reachableByMailOnly())
            ->each(fn (Employee $watcher) => Notification::route('mail', $watcher->email)
                ->notify(new TeamTicketNotification($ticket, $event, ['mail'], $actorName, $note, TeamTicketEventEnum::AUDIENCE_WATCHER)));
    }

    /**
     * @param  Collection<int, User>  $approvers
     */
    public function exemptionRequested(SlaExemption $exemption, Collection $approvers): void
    {
        $this->dispatch(TeamTicketEventEnum::ExemptionRequested, $exemption->ticket, $exemption->requestedBy, [
            'recipients' => $approvers->all(),
            'note' => $exemption->reason->getLabel().': '.$exemption->note,
        ]);
    }

    public function exemptionDecided(SlaExemption $exemption): void
    {
        $this->dispatch(TeamTicketEventEnum::ExemptionDecided, $exemption->ticket, $exemption->decidedBy, [
            'requester' => $exemption->requestedBy,
            'note' => $exemption->status->getLabel().($exemption->decision_note ? ': '.$exemption->decision_note : ''),
        ]);
    }

    public function holdOverdue(TicketHold $hold): void
    {
        $this->dispatch(TeamTicketEventEnum::HoldOverdue, $hold->ticket, null, [
            'note' => $hold->reasonLabel().($hold->note ? ': '.$hold->note : ''),
        ]);
    }

    public function responseWarning(TicketSlaCycle $cycle): void
    {
        $this->dispatch(TeamTicketEventEnum::ResponseWarning, $cycle->ticket, null);
    }

    public function responseBreached(TicketSlaCycle $cycle): void
    {
        $this->dispatch(TeamTicketEventEnum::ResponseBreached, $cycle->ticket, null);
    }

    public function slaWarning(TicketSlaCycle $cycle): void
    {
        $this->dispatch(TeamTicketEventEnum::SlaWarning, $cycle->ticket, null);
    }

    public function slaBreached(TicketSlaCycle $cycle): void
    {
        $this->dispatch(TeamTicketEventEnum::SlaBreached, $cycle->ticket, null);
    }

    public function slaEscalated(TicketSlaCycle $cycle): void
    {
        $this->dispatch(TeamTicketEventEnum::SlaEscalated, $cycle->ticket, null);
    }

    /**
     * @param  array<int, array{0: User|Employee|null, 1: string, 2: bool, 3?: ?string, 4?: string}>  $plan  [recipient, level, push, preference, audience]
     */
    private function deliver(TeamTicketEventEnum $event, Ticket $ticket, ?User $actor, array $plan, ?string $note, bool $excludeActor = true): void
    {
        // bell: like info, but not silenced by muting the request.
        $rank = ['info' => 1, 'bell' => 2, 'important' => 3, 'action' => 4];

        /** @var Collection<int, array{user: User, level: string, push: bool}> $recipients */
        $recipients = collect($plan)
            // Nothing goes to an account that is closed (e.g. a requester who left).
            ->filter(fn (array $row): bool => $row[0] instanceof User && $this->access->mayEnter($row[0]))
            ->reject(fn (array $row): bool => $excludeActor && $actor !== null && (int) $row[0]->id === (int) $actor->id)
            ->map(fn (array $row): array => ['user' => $row[0], 'level' => $row[1], 'push' => $row[2], 'preference' => $row[3] ?? null, 'audience' => $row[4] ?? null])
            ->sortByDesc(fn (array $row): int => $rank[$row['level']])
            ->unique(fn (array $row): int => $row['user']->id);

        $actorName = $actor?->employee?->name ?? $actor?->name;

        $phoneSent = false;

        foreach ($recipients as ['user' => $user, 'level' => $level, 'push' => $push, 'preference' => $preference, 'audience' => $audience]) {
            if ($level === 'info' && ! $this->wantsInfo($ticket, $user)) {
                continue;
            }

            $channels = in_array($level, ['info', 'bell'], true) ? ['database'] : ['database', 'mail'];

            if ($preference !== null) {
                $channels = array_values(array_filter($channels, fn (string $channel): bool => $user->wantsNotification($preference, $channel)));

                if ($channels === []) {
                    continue;
                }
            }

            if (blank($user->email) && in_array('mail', $channels, true)) {
                $channels = ['database'];

                Log::warning('Mail skipped: recipient has no e-mail address.', [
                    'notification' => TeamTicketNotification::class,
                    'event' => $event->value,
                    'ticket_no' => $ticket->ticket_no,
                    'user_id' => $user->id,
                    'name' => $user->name,
                ]);
            }

            $user->notify(new TeamTicketNotification($ticket, $event, $channels, $actorName, $note, $audience));

            if ($push) {
                $this->fcm->sendToUser(
                    $user,
                    $ticket->ticket_no.' • '.$event->title($audience),
                    $actorName ? __('ui.event_by', ['name' => $actorName]) : $event->description($audience),
                    TeamTicketNotification::urlFor($ticket, $event),
                    $phoneSent ? null : MobilePush::forEvent($event, $ticket, $audience),
                );

                // A test site sends every phone push to the same people: once per event is enough.
                $phoneSent = FcmService::isRestricted();
            }
        }
    }

    private function wantsInfo(Ticket $ticket, User $user): bool
    {
        return ! $ticket->isMutedBy($user) && $user->wantsNotification(self::INFO_PREFERENCE, 'database');
    }

    /**
     * Members who could take an unassigned request themselves, those at
     * work first.
     *
     * @return array<int, array{0: ?User, 1: string, 2: bool}>
     */
    private function poolRows(Ticket $ticket): array
    {
        if (! $ticket->team?->allow_self_assign) {
            return [];
        }

        $members = $ticket->team->members()->where('employees.status', ActiveStatusEnum::ACTIVE)->with('company')->get();

        // Those at work now (HR's work calendar; no plan counts as at
        // work). When nobody is, everybody hears, so nothing waits unseen.
        $calendar = app(WorkCalendarService::class);
        $atWork = $members->reject(fn (Employee $member): bool => in_array($calendar->statusAt($member), [WorkCalendarService::OFF, WorkCalendarService::LEAVE], true));

        return ($atWork->isNotEmpty() ? $atWork : $members)
            ->map(fn (Employee $member): array => [$this->userOf($member), 'bell', true])
            ->all();
    }

    private function userOf(?Employee $employee): ?User
    {
        return $employee?->panelUser();
    }

    /**
     * @return Collection<int, User>
     */
    private function escalationRecipients(): Collection
    {
        if (! Permission::query()->where('name', self::PERMISSION_ESCALATION)->exists()) {
            return collect();
        }

        return User::permission(self::PERMISSION_ESCALATION)->where('status', UserStatusEnum::ACTIVE)->get();
    }
}

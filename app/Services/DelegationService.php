<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\UserStatusEnum;
use App\Models\Delegation;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Settings\GeneralSettings;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delegations, and the one place that answers "may this person manage this
 * team?". A supervisor manages their teams; a delegate manages those of the
 * grantor's teams and with those rights the grantor gave, while it runs.
 *
 * Rules:
 *  - Only people holding PERMISSION_GRANT may delegate, and only what they
 *    have themselves: rights on teams they supervise, and the exemption
 *    approval if they hold it.
 *  - What is delegated cannot be delegated again.
 *  - A delegation holds only while the grantor still has what they gave
 *    (still supervises the team, still holds the approval, account active):
 *    a new supervisor never inherits the old one's delegates.
 */
class DelegationService
{
    public const PERMISSION_GRANT = 'delegation.grant';

    /**
     * Assign and hand over, and take requests off hold.
     */
    public const ASSIGN = 'assign';

    public const TRANSFER = 'transfer';

    public const REJECT = 'reject';

    public const CANCEL = 'cancel';

    public const REQUEST_EXEMPTION = 'request_exemption';

    public const VIEW_REPORT = 'view_report';

    /**
     * Not tied to a team: the grantor's right to decide exemptions.
     */
    public const APPROVE_EXEMPTION = 'approve_exemption';

    public const TEAM_RIGHTS = [self::ASSIGN, self::TRANSFER, self::REJECT, self::CANCEL, self::REQUEST_EXEMPTION, self::VIEW_REPORT];

    /**
     * Rights that act on requests. Only these make somebody follow the
     * team's requests (see them, add notes, get the supervisor's notices);
     * the report alone does not.
     */
    public const REQUEST_RIGHTS = [self::ASSIGN, self::TRANSFER, self::REJECT, self::CANCEL, self::REQUEST_EXEMPTION];

    /**
     * Rights whose notices can be passed on (the report has none).
     */
    public const NOTIFIED_RIGHTS = [...self::REQUEST_RIGHTS, self::APPROVE_EXEMPTION];

    /**
     * Team notices meant for the supervisor stay with them.
     */
    public const NOTIFY_GRANTOR = 'grantor';

    public const NOTIFY_BOTH = 'both';

    /**
     * Only the delegate gets them while the delegation runs.
     */
    public const NOTIFY_DELEGATE = 'delegate';

    /**
     * @var array<int, Collection<int, Delegation>>
     */
    private array $received = [];

    /**
     * @return array<string, string>
     */
    public static function rightLabels(): array
    {
        return collect([...self::TEAM_RIGHTS, self::APPROVE_EXEMPTION])
            ->mapWithKeys(fn (string $right): array => [$right => __('ui.delegation_right_'.$right)])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function notifyLabels(): array
    {
        return collect([self::NOTIFY_GRANTOR, self::NOTIFY_BOTH, self::NOTIFY_DELEGATE])
            ->mapWithKeys(fn (string $mode): array => [$mode => __('ui.delegation_notify_'.$mode)])
            ->all();
    }

    // ── Asking ──────────────────────────────────────────────────────────

    /**
     * The team's supervisor, an administrator, or somebody holding the right
     * on this team through a running delegation.
     */
    public function may(User $user, Team $team, string $right): bool
    {
        return $user->hasRole('super_admin')
            || $this->supervises($user, $team)
            || in_array((int) $team->id, $this->delegatedTeamIds($user, $right), true);
    }

    /**
     * Supervisor, administrator, or a delegate with a request right: follows
     * the team's requests.
     */
    public function managesTeam(User $user, Team $team): bool
    {
        return $user->hasRole('super_admin') || in_array((int) $team->id, $this->managedTeamIds($user), true);
    }

    public function supervises(User $user, Team $team): bool
    {
        return $team->supervisor_employee_id !== null && in_array((int) $team->supervisor_employee_id, $user->employeeIds(), true);
    }

    /**
     * Teams the user supervises plus those delegated to them with a request
     * right.
     *
     * @return array<int, int>
     */
    public function managedTeamIds(User $user): array
    {
        return array_values(array_unique([...$this->supervisedTeamIds($user), ...$this->delegatedTeamIds($user)]));
    }

    /**
     * @return array<int, int>
     */
    public function supervisedTeamIds(User $user): array
    {
        $employeeIds = $user->employeeIds();

        return $employeeIds === [] ? [] : Team::query()->whereIn('supervisor_employee_id', $employeeIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Teams delegated to the user with the right (any request right when
     * null).
     *
     * @return array<int, int>
     */
    public function delegatedTeamIds(User $user, ?string $right = null): array
    {
        return $this->receivedBy($user)
            ->filter(fn (Delegation $delegation): bool => $right === null
                ? array_intersect(self::REQUEST_RIGHTS, $delegation->rights) !== []
                : in_array($right, $delegation->rights, true))
            ->flatMap(fn (Delegation $delegation): array => $this->heldTeamIds($delegation))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Grantors on whose behalf the user may decide exemptions now.
     *
     * @return Collection<int, User>
     */
    public function approvalGrantors(User $user): Collection
    {
        return $this->receivedBy($user)
            ->filter(fn (Delegation $delegation): bool => in_array(self::APPROVE_EXEMPTION, $delegation->rights, true)
                && $this->holdsApproval($delegation->grantor))
            ->map(fn (Delegation $delegation): User => $delegation->grantor)
            ->unique('id')
            ->values();
    }

    /**
     * Who gets the notices meant for the team's supervisor: the supervisor
     * unless a running delegation keeps them for the delegate only, plus
     * delegates who asked to receive them.
     *
     * @return Collection<int, User>
     */
    public function supervisorRecipients(?Team $team): Collection
    {
        if ($team === null) {
            return collect();
        }

        $delegations = Delegation::query()
            ->active()
            ->whereHas('teams', fn ($query) => $query->whereKey($team->id))
            ->with(['grantor', 'delegate', 'teams'])
            ->get()
            ->filter(fn (Delegation $delegation): bool => $this->holds($delegation)
                && in_array((int) $team->id, $this->heldTeamIds($delegation), true)
                && array_intersect(self::REQUEST_RIGHTS, $delegation->rights) !== []);

        $keepSupervisor = $delegations->doesntContain(fn (Delegation $delegation): bool => $delegation->notify_mode === self::NOTIFY_DELEGATE);

        return collect([$keepSupervisor ? $team->supervisor?->panelUser() : null])
            ->merge($delegations
                ->filter(fn (Delegation $delegation): bool => $delegation->notify_mode !== self::NOTIFY_GRANTOR)
                ->map(fn (Delegation $delegation): ?User => $delegation->delegate?->panelUser()))
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * The supervisor the user acts for on this team, when they act as a
     * delegate (recorded on the request's history).
     */
    public function actingFor(User $user, Team $team): ?User
    {
        if ($user->hasRole('super_admin') || $this->supervises($user, $team)) {
            return null;
        }

        return $this->receivedBy($user)
            ->first(fn (Delegation $delegation): bool => in_array((int) $team->id, $this->heldTeamIds($delegation), true))
            ?->grantor;
    }

    // ── Giving ──────────────────────────────────────────────────────────

    public function canGrant(User $user): bool
    {
        return $user->can(self::PERMISSION_GRANT) && $this->grantableRights($user) !== [];
    }

    /**
     * Administrators and team managers see and end every delegation.
     */
    public function canManageAll(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->can(LeaverService::MANAGE_TEAMS_PERMISSION);
    }

    /**
     * Active teams the user supervises.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Team>
     */
    public function grantableTeams(User $user): \Illuminate\Database\Eloquent\Collection
    {
        $employeeIds = $user->employeeIds();

        return Team::query()
            ->active()
            ->whereIn('supervisor_employee_id', $employeeIds === [] ? [0] : $employeeIds)
            ->orderBy('name')
            ->get();
    }

    /**
     * What the user has to give: the team rights when they supervise a team,
     * the approval when they hold it themselves (not through a delegation).
     *
     * @return array<int, string>
     */
    public function grantableRights(User $user): array
    {
        return [
            ...($this->grantableTeams($user)->isNotEmpty() ? self::TEAM_RIGHTS : []),
            ...($this->holdsApproval($user) ? [self::APPROVE_EXEMPTION] : []),
        ];
    }

    /**
     * @param  array{delegate_employee_id: int, team_ids?: array<int, int>, rights: array<int, string>, notify_mode?: string, starts_at?: mixed, ends_at?: mixed, note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function grant(User $grantor, array $data): Delegation
    {
        $rights = array_values(array_unique($data['rights'] ?? []));
        $teamIds = array_values(array_unique(array_map('intval', $data['team_ids'] ?? [])));
        $startsAt = filled($data['starts_at'] ?? null) ? CarbonImmutable::parse($data['starts_at']) : CarbonImmutable::now();
        $endsAt = filled($data['ends_at'] ?? null) ? CarbonImmutable::parse($data['ends_at']) : null;
        $delegate = Employee::query()->find($data['delegate_employee_id'] ?? null);
        $notify = $data['notify_mode'] ?? self::NOTIFY_GRANTOR;
        $errors = [];

        if (! $grantor->can(self::PERMISSION_GRANT)) {
            $errors['rights'] = __('ui.delegation_error_no_permission');
        }

        if ($delegate === null || $delegate->status !== ActiveStatusEnum::ACTIVE) {
            $errors['delegate_employee_id'] = __('ui.delegation_error_delegate');
        } elseif (in_array((int) $delegate->id, $grantor->employeeIds(), true)) {
            $errors['delegate_employee_id'] = __('ui.delegation_error_self');
        }

        if ($rights === []) {
            $errors['rights'] = __('ui.delegation_error_no_rights');
        } elseif (array_diff($rights, $this->grantableRights($grantor)) !== []) {
            $errors['rights'] = __('ui.delegation_error_rights_not_yours');
        }

        $teamRights = array_intersect($rights, self::TEAM_RIGHTS) !== [];

        if ($teamRights && $teamIds === []) {
            $errors['team_ids'] = __('ui.delegation_error_no_teams');
        } elseif (array_diff($teamIds, $this->grantableTeams($grantor)->modelKeys()) !== []) {
            $errors['team_ids'] = __('ui.delegation_error_teams_not_yours');
        }

        if (! array_key_exists($notify, self::notifyLabels())) {
            $errors['notify_mode'] = __('ui.delegation_error_notify');
        }

        if ($endsAt !== null && ! $endsAt->greaterThan($startsAt)) {
            $errors['ends_at'] = __('ui.delegation_error_dates');
        } elseif ($endsAt !== null && $endsAt->isPast()) {
            $errors['ends_at'] = __('ui.delegation_error_past');
        }

        $limit = max(1, app(GeneralSettings::class)->max_active_delegations);

        // Somebody who left no longer takes up a place.
        $running = Delegation::query()->notOver()->where('grantor_user_id', $grantor->id)
            ->whereHas('delegate', fn ($query) => $query->where('status', ActiveStatusEnum::ACTIVE))
            ->count();

        if ($running >= $limit) {
            $errors['delegate_employee_id'] ??= __('ui.delegation_error_limit', ['count' => $limit]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $delegation = DB::transaction(function () use ($grantor, $delegate, $rights, $teamIds, $teamRights, $notify, $startsAt, $endsAt, $data): Delegation {
            $delegation = Delegation::query()->create([
                'grantor_user_id' => $grantor->id,
                'delegate_employee_id' => $delegate->id,
                'rights' => $rights,
                // Notices go to somebody who acts: on requests or on exemptions.
                'notify_mode' => array_intersect($rights, self::NOTIFIED_RIGHTS) !== [] ? $notify : self::NOTIFY_GRANTOR,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
            ]);

            $delegation->teams()->sync($teamRights ? $teamIds : []);

            return $delegation;
        });

        $this->tellDelegate($delegation, 'ui.delegation_given_title', 'ui.delegation_given_body');
        $this->received = [];

        return $delegation;
    }

    public function canRevoke(Delegation $delegation, User $user): bool
    {
        return $delegation->revoked_at === null
            && ! in_array($delegation->state(), ['ended', 'revoked'], true)
            && ((int) $delegation->grantor_user_id === (int) $user->id || $this->canManageAll($user));
    }

    public function revoke(Delegation $delegation, User $by): Delegation
    {
        if (! $this->canRevoke($delegation, $by)) {
            throw ValidationException::withMessages(['delegation' => __('ui.delegation_error_revoke')]);
        }

        $delegation->update(['revoked_at' => now(), 'revoked_by_user_id' => $by->id]);
        $this->tellDelegate($delegation, 'ui.delegation_revoked_title', 'ui.delegation_revoked_body');
        $this->received = [];

        return $delegation;
    }

    // ── Internals ───────────────────────────────────────────────────────

    /**
     * Running delegations given to the user that still hold.
     *
     * @return Collection<int, Delegation>
     */
    private function receivedBy(User $user): Collection
    {
        $employeeIds = $user->employeeIds();

        if ($employeeIds === []) {
            return collect();
        }

        return $this->received[$user->id] ??= Delegation::query()
            ->active()
            ->whereIn('delegate_employee_id', $employeeIds)
            ->with(['grantor', 'teams'])
            ->get()
            ->filter(fn (Delegation $delegation): bool => $this->holds($delegation))
            ->values();
    }

    /**
     * The grantor can still stand behind it.
     */
    private function holds(Delegation $delegation): bool
    {
        return $delegation->grantor !== null && $delegation->grantor->status === UserStatusEnum::ACTIVE;
    }

    /**
     * Teams of the delegation the grantor still supervises.
     *
     * @return array<int, int>
     */
    private function heldTeamIds(Delegation $delegation): array
    {
        $grantorIds = $delegation->grantor?->employeeIds() ?? [];

        return $delegation->teams
            ->filter(fn (Team $team): bool => $team->supervisor_employee_id !== null && in_array((int) $team->supervisor_employee_id, $grantorIds, true))
            ->map(fn (Team $team): int => (int) $team->id)
            ->values()
            ->all();
    }

    /**
     * Holds the exemption approval through a role, not through a delegation.
     */
    private function holdsApproval(?User $user): bool
    {
        return $user !== null && $user->status === UserStatusEnum::ACTIVE
            && ($user->hasRole('super_admin') || $user->getAllPermissions()->contains('name', SlaExemptionService::PERMISSION_APPROVE));
    }

    private function tellDelegate(Delegation $delegation, string $title, string $body): void
    {
        $user = $delegation->delegate?->panelUser();

        if ($user === null) {
            return;
        }

        Notification::make()
            ->info()
            ->title(__($title, ['name' => $delegation->grantor?->employee?->name ?? $delegation->grantor?->name]))
            ->body(__($body, [
                'rights' => collect($delegation->rights)->map(fn (string $right): string => self::rightLabels()[$right] ?? $right)->implode(', '),
                'teams' => $delegation->teams()->pluck('name')->implode(', ') ?: '—',
                'until' => $delegation->ends_at?->translatedFormat('d M Y H:i') ?? __('ui.delegation_until_revoked'),
            ]))
            ->sendToDatabase($user);
    }
}

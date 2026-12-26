<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\TeamResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Somebody who left the company: no HR record of the person (same TC) is
 * active any more. Runs after every HR sync and is safe to repeat.
 *
 *  - the panel account is switched off and its sessions end at once (also
 *    right when HR's message arrives, see personChanged()),
 *  - open tickets assigned to them go back to the team pool,
 *  - they leave the teams they were a member of,
 *  - a team they supervised is reported to the team managers (a person
 *    must pick the new supervisor).
 *
 * History (resolved tickets, performance, logs) is kept as it is.
 */
class LeaverService
{
    public const MANAGE_TEAMS_PERMISSION = 'update_team';

    private const OPEN_STATUSES = [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD];

    /** Away longer than this, a returning person starts with the default role. */
    private const KEEPS_ROLES_DAYS = 3;

    public function __construct(private TicketWorkflowService $workflow, private AccountAccess $access) {}

    /**
     * @return array{accounts: int, reopened: int, tickets: int, memberships: int, supervised_teams: int}
     */
    public function handle(): array
    {
        $leavers = $this->linkedLeavers();

        $result = [
            'accounts' => $this->deactivateAccounts(),
            'reopened' => $this->reopenAccounts(),
            'tickets' => $this->returnTickets($leavers),
            'memberships' => DB::table('team_members')->whereIn('employee_id', $leavers->keys())->delete(),
            'supervised_teams' => $this->reportSupervisors($leavers),
        ];

        if (array_sum($result) > 0) {
            Log::info('Ayrılan personel işlendi.', $result);
        }

        return $result;
    }

    /**
     * Whether no HR record of the person is active.
     */
    public static function hasLeft(Employee $employee): bool
    {
        return Employee::query()
            ->whereKey($employee->personIds())
            ->get()
            ->doesntContain(fn (Employee $record): bool => $record->isWorking());
    }

    /**
     * Inactive records still holding tickets, team seats or a team, whose
     * person has no active record.
     *
     * @return Collection<int, Employee> keyed by id
     */
    private function linkedLeavers(): Collection
    {
        $linkedIds = Ticket::query()->whereNotNull('team_id')->whereIn('status', self::OPEN_STATUSES)->whereNotNull('employee_id')->pluck('employee_id')
            ->merge(DB::table('team_members')->pluck('employee_id'))
            ->merge(Team::query()->whereNotNull('supervisor_employee_id')->pluck('supervisor_employee_id'))
            ->unique();

        return Employee::query()
            ->whereKey($linkedIds)
            ->where('status', '!=', ActiveStatusEnum::ACTIVE)
            ->get()
            ->filter(fn (Employee $employee): bool => self::hasLeft($employee))
            ->keyBy('id');
    }

    /**
     * HR said something new about a person: their accounts follow at once.
     */
    public function personChanged(Employee $employee): void
    {
        $records = $employee->personRecords();

        User::query()
            ->where(fn (Builder $q) => $q
                ->whereKey($employee->personUserIds())
                ->orWhereIn('keycloak_sub', $records->pluck('keycloak_sub')->filter())
                ->orWhereIn('employee_id', $records->pluck('employee_id')->filter()))
            ->get()
            ->each(fn (User $user) => $this->refreshAccount($user));
    }

    /**
     * Closes the account of somebody who left, opens it again for somebody
     * who came back. Accounts an administrator closed stay closed.
     */
    public function refreshAccount(User $user): void
    {
        if ($user->status === UserStatusEnum::ACTIVE) {
            if ($this->access->hasLeft($user) || $this->access->namesakesLeft($user)) {
                $this->closeAccount($user);
            }
        } elseif ($user->status === UserStatusEnum::INACTIVE && $user->left_at !== null
            && $this->access->isKnownToHr($user) && ! $this->access->hasLeft($user)) {
            $this->reopenAccount($user);
        }
    }

    private function deactivateAccounts(): int
    {
        $before = User::query()->where('status', UserStatusEnum::ACTIVE)->count();

        User::query()->where('status', UserStatusEnum::ACTIVE)
            ->chunkById(200, fn (Collection $users) => $users->each(fn (User $user) => $this->refreshAccount($user)));

        return $before - User::query()->where('status', UserStatusEnum::ACTIVE)->count();
    }

    private function reopenAccounts(): int
    {
        return User::query()->where('status', UserStatusEnum::INACTIVE)->whereNotNull('left_at')->get()
            ->each(fn (User $user) => $this->refreshAccount($user))
            ->where('status', UserStatusEnum::ACTIVE)
            ->count();
    }

    /**
     * Saving the status also ends the sessions and devices (User::booted()).
     */
    private function closeAccount(User $user): void
    {
        $user->forceFill(['status' => UserStatusEnum::INACTIVE, 'left_at' => now()])->save();

        Log::info('Ayrılan personelin panel hesabı kapatıldı.', ['user_id' => $user->id, 'username' => $user->username]);
    }

    /**
     * HR correcting itself within days changes nothing; somebody hired again
     * later does not get their old rights back by themselves.
     */
    private function reopenAccount(User $user): void
    {
        $keepsRoles = $user->left_at->greaterThan(now()->subDays(self::KEEPS_ROLES_DAYS));

        $user->forceFill(['status' => UserStatusEnum::ACTIVE, 'left_at' => null])->save();

        if (! $keepsRoles) {
            $user->syncPermissions([]);
            $user->syncRoles([Role::findOrCreate('default', 'web')]);
            $user->extraCompanies()->detach();
        }

        app(SupervisorRoleService::class)->syncUser($user);

        Log::info('İşe dönen personelin panel hesabı açıldı.', ['user_id' => $user->id, 'username' => $user->username, 'roles_kept' => $keepsRoles]);
    }

    /**
     * @param  Collection<int, Employee>  $leavers
     */
    private function returnTickets(Collection $leavers): int
    {
        if ($leavers->isEmpty()) {
            return 0;
        }

        $count = 0;

        Ticket::query()
            ->whereNotNull('team_id')
            ->whereIn('status', self::OPEN_STATUSES)
            ->whereIn('employee_id', $leavers->keys())
            ->get()
            ->each(function (Ticket $ticket) use ($leavers, &$count): void {
                try {
                    $this->workflow->returnToPool($ticket, __('ui.leaver_returned_note', ['name' => $leavers[$ticket->employee_id]->name]));
                    $count++;
                } catch (Throwable $exception) {
                    Log::warning('Ayrılan personelin talebi havuza döndürülemedi.', ['ticket_id' => $ticket->id, 'error' => $exception->getMessage()]);
                }
            });

        return $count;
    }

    /**
     * Each team is reported once per supervisor that left.
     *
     * @param  Collection<int, Employee>  $leavers
     */
    private function reportSupervisors(Collection $leavers): int
    {
        $teams = Team::query()->whereIn('supervisor_employee_id', $leavers->keys())->get()
            ->filter(fn (Team $team): bool => Cache::add("leaver-supervisor:{$team->id}:{$team->supervisor_employee_id}", true, now()->addDays(90)));

        $managers = $teams->isEmpty() ? collect() : $this->teamManagers();

        foreach ($teams as $team) {
            if ($managers->isEmpty()) {
                continue;
            }

            Notification::make()
                ->warning()
                ->title(__('ui.leaver_supervisor_title'))
                ->body(__('ui.leaver_supervisor_body', ['team' => $team->name, 'name' => $leavers[$team->supervisor_employee_id]->name]))
                ->actions([Action::make('open')->label(__('ui.open_team'))->url(TeamResource::getUrl('edit', ['record' => $team]))->markAsRead()])
                ->sendToDatabase($managers);
        }

        return $teams->count();
    }

    /**
     * @return Collection<int, User>
     */
    private function teamManagers(): Collection
    {
        $users = collect();

        if (Role::query()->where('name', 'super_admin')->exists()) {
            $users = $users->merge(User::role('super_admin')->get());
        }

        if (Permission::query()->where('name', self::MANAGE_TEAMS_PERMISSION)->exists()) {
            $users = $users->merge(User::permission(self::MANAGE_TEAMS_PERMISSION)->get());
        }

        return $users->where('status', UserStatusEnum::ACTIVE)->unique('id')->values();
    }
}

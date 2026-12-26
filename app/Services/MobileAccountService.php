<?php

namespace App\Services;

use App\Enums\UserStatusEnum;
use App\Exceptions\MobileAuthException;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * The panel account behind a mobile request. The person is found by the
 * TC kimlik no from the token (HR feed), and acts with the same account
 * and rights as in the panel: an existing account is reused (by Keycloak
 * id, TC or e-mail); somebody who never signed in gets one with the
 * default role, like a first panel login.
 */
class MobileAccountService
{
    /** Address of an account opened for someone without an e-mail. */
    public const PLACEHOLDER_DOMAIN = '@mobil.invalid';

    public function __construct(
        private SupervisorRoleService $supervisorRoles,
        private PersonEmailService $emails,
        private AccountAccess $access,
        private LeaverService $leavers,
    ) {}

    /**
     * @param  ?string  $email  corporate address from the signed token
     */
    public function userFor(string $tc, ?string $email = null): User
    {
        $records = Employee::query()
            ->where('tc_no', $tc)
            ->orderByDesc('status')
            ->orderByDesc('id')
            ->get();

        if ($records->isEmpty()) {
            throw new MobileAuthException('person_not_found', 403);
        }

        $employee = $records->first(fn (Employee $record): bool => $record->isWorking());

        if ($employee === null) {
            throw new MobileAuthException('person_inactive', 403);
        }

        $this->emails->fillFromSignIn($employee, $email);

        $user = $this->existingAccount($employee, $tc);

        if ($user !== null) {
            $this->leavers->refreshAccount($user);
        }

        if ($user !== null && ! $this->access->mayEnter($user)) {
            throw new MobileAuthException('account_inactive', 403);
        }

        $user ??= $this->createAccount($employee, $tc);

        if (blank($user->tc_no) || (blank($user->keycloak_sub) && filled($employee->keycloak_sub))) {
            $user->forceFill([
                'tc_no' => $user->tc_no ?: $tc,
                'keycloak_sub' => $user->keycloak_sub ?: $employee->keycloak_sub,
            ])->save();
        }

        // An account opened before the person had an e-mail gets the real one.
        $real = Str::lower(trim((string) $employee->email));

        if (str_ends_with((string) $user->email, self::PLACEHOLDER_DOMAIN) && $real !== ''
            && ! User::withoutGlobalScopes()->whereKeyNot($user->id)->whereRaw('LOWER(email) = ?', [$real])->exists()) {
            $user->forceFill(['email' => $real])->save();
        }

        return $user;
    }

    private function existingAccount(Employee $employee, string $tc): ?User
    {
        $email = Str::lower(trim((string) $employee->email));

        return User::withoutGlobalScopes()
            ->where(fn ($query) => $query
                ->where('tc_no', $tc)
                ->when(filled($employee->keycloak_sub), fn ($q) => $q->orWhere('keycloak_sub', $employee->keycloak_sub))
                ->when($email !== '', fn ($q) => $q->orWhereRaw('LOWER(email) = ?', [$email])))
            ->whereNull('deleted_at')
            ->whereNotNull('username')
            ->orderByRaw('CASE WHEN tc_no = ? THEN 0 ELSE 1 END', [$tc])
            ->orderByDesc('status')
            ->first();
    }

    private function createAccount(Employee $employee, string $tc): User
    {
        $email = Str::lower(trim((string) $employee->email));
        $emailFree = $email !== '' && ! User::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [$email])->exists();
        $username = $emailFree ? Str::before($email, '@') : null;

        if ($username === null || User::withoutGlobalScopes()->where('username', $username)->exists()) {
            $username = 'mobil-'.$employee->id;
        }

        $user = User::create([
            'username' => $username,
            'name' => $employee->name,
            'email' => $emailFree ? $email : 'mobil-'.$employee->id.self::PLACEHOLDER_DOMAIN,
            'status' => UserStatusEnum::ACTIVE,
            'password' => Hash::make(Str::random(40)),
            'employee_id' => $employee->employee_id,
        ]);

        $user->forceFill(['tc_no' => $tc, 'keycloak_sub' => $employee->keycloak_sub])->save();
        $user->assignRole(Role::findOrCreate('default', 'web'));
        $this->supervisorRoles->syncUser($user);

        return $user;
    }
}

<?php

namespace App\Services;

use App\Enums\UserStatusEnum;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Spatie\Permission\Models\Role;

/**
 * Turns a Keycloak login into a panel account.
 *
 * The account is found by Keycloak's id (sub); on the first Keycloak login by
 * the AD username (preferred_username), then by e-mail, and the sub is stored.
 * Somebody unknown gets a new account with the default role, as with LDAP.
 */
class KeycloakLoginService
{
    /**
     * @return array{success: bool, message: string, user?: User}
     */
    public function login(SocialiteUser $keycloakUser): array
    {
        $sub = (string) $keycloakUser->getId();
        $username = self::usernameFrom($keycloakUser->getNickname());
        $email = filled($keycloakUser->getEmail()) ? Str::lower(trim((string) $keycloakUser->getEmail())) : null;

        if ($sub === '' || ($username === null && $email === null)) {
            Log::warning('Keycloak girişi: sub, kullanıcı adı veya e-posta gelmedi.');

            return ['success' => false, 'message' => __('ui.keycloak_login_failed')];
        }

        $user = $this->findUser($sub, $username, $email);

        if ($user && $user->keycloak_sub !== null && $user->keycloak_sub !== $sub) {
            Log::warning('Keycloak girişi: hesap başka bir Keycloak kimliğine bağlı.', ['user_id' => $user->id]);

            return ['success' => false, 'message' => __('ui.keycloak_account_conflict')];
        }

        if ($user && ! $user->status?->is(UserStatusEnum::ACTIVE)) {
            return ['success' => false, 'message' => __('ui.access_denied')];
        }

        if (! $user && $email === null) {
            Log::warning('Keycloak girişi: yeni hesap için e-posta gelmedi.');

            return ['success' => false, 'message' => __('ui.keycloak_login_failed')];
        }

        $user = $user
            ? $this->updateUser($user, $keycloakUser, $sub, $username, $email)
            : $this->createUser($keycloakUser, $sub, $username, $email);

        app(PersonEmailService::class)->fillFromSignIn($user->employee, $email);
        app(SupervisorRoleService::class)->syncUser($user);

        return ['success' => true, 'message' => __('ui.login_success'), 'user' => $user];
    }

    /**
     * "ali.veli", "ALI.VELI@gursoy.local" and "GURSOY\ali.veli" are all ali.veli.
     */
    public static function usernameFrom(?string $value): ?string
    {
        $value = Str::lower(trim((string) $value));
        $value = Str::afterLast($value, '\\');
        $value = Str::before($value, '@');

        return $value === '' ? null : $value;
    }

    protected function findUser(string $sub, ?string $username, ?string $email): ?User
    {
        return User::query()->where('keycloak_sub', $sub)->first()
            ?? ($username ? User::query()->whereRaw('LOWER(username) = ?', [$username])->first() : null)
            ?? ($email ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first() : null);
    }

    protected function updateUser(User $user, SocialiteUser $keycloakUser, string $sub, ?string $username, ?string $email): User
    {
        $user->fill(array_filter([
            'username' => blank($user->username) ? $username : null,
            'email' => $this->emailFreeFor($user, $email),
            'name' => $keycloakUser->getName(),
            'first_name' => $keycloakUser->getRaw()['given_name'] ?? null,
            'last_name' => $keycloakUser->getRaw()['family_name'] ?? null,
            'employee_id' => blank($user->employee_id) ? $this->employeeIdFor($user->tc_no, $email) : null,
        ], fn (mixed $value): bool => filled($value)));

        $user->keycloak_sub = $sub;
        $user->save();

        return $user;
    }

    protected function createUser(SocialiteUser $keycloakUser, string $sub, ?string $username, ?string $email): User
    {
        $raw = $keycloakUser->getRaw();

        $user = User::create([
            'username' => $username ?? Str::before($email, '@'),
            'email' => $email,
            'name' => $keycloakUser->getName() ?: ($username ?? $email),
            'first_name' => $raw['given_name'] ?? null,
            'last_name' => $raw['family_name'] ?? null,
            'status' => UserStatusEnum::ACTIVE,
            'password' => Hash::make(Str::random(40)),
            'employee_id' => $this->employeeIdFor(null, $email),
        ]);

        $user->keycloak_sub = $sub;
        $user->save();

        $user->assignRole(Role::findOrCreate('default'));

        return $user;
    }

    /**
     * Another account may already hold the address; then the e-mail is left
     * as it is rather than failing the login.
     */
    protected function emailFreeFor(User $user, ?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $taken = User::withoutGlobalScopes()->withTrashed()
            ->whereKeyNot($user->getKey())
            ->whereRaw('LOWER(email) = ?', [$email])
            ->exists();

        return $taken ? null : $email;
    }

    protected function employeeIdFor(?string $tcNo, ?string $email): mixed
    {
        $employee = (filled($tcNo) ? Employee::query()->where('tc_no', $tcNo)->orderByDesc('status')->orderByDesc('id')->first() : null)
            ?? ($email ? Employee::query()->where('email', $email)->orderByDesc('status')->orderByDesc('id')->first() : null);

        return $employee?->employee_id;
    }
}

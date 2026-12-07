<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Models\Employee;
use App\Support\CompanyEmail;
use Illuminate\Support\Str;

/**
 * HR (GYS.HR) has no e-mail for many people, but their sign-in (Keycloak,
 * the mobile token) carries their corporate address. When someone signs in
 * and their HR record has no e-mail, that address is written there, so
 * they get mail and can be picked as CC. An address HR sends later wins;
 * an empty one from HR never erases it.
 */
class PersonEmailService
{
    public function fillFromSignIn(?Employee $employee, ?string $email): void
    {
        $email = Str::lower(trim((string) $email));

        if ($employee === null || filled($employee->email) || ! CompanyEmail::isCorporate($email)) {
            return;
        }

        // Never take over an address another active person holds in HR.
        $taken = Employee::query()
            ->whereKeyNot($employee->getKey())
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->exists();

        if (! $taken) {
            $employee->forceFill(['email' => $email])->save();
        }
    }
}

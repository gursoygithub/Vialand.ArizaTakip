<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\User;
use App\Services\OrgUnitService;
use Illuminate\Support\Collection;

/**
 * "Yöneticimi bilgilendir": the requester's HR managers, who join the
 * request as CC. Like any CC they need a corporate address; those without
 * one are listed apart so the form can say who cannot be told.
 */
class RequesterManagers
{
    /**
     * @return array{reachable: Collection<int, Employee>, unreachable: Collection<int, Employee>}
     */
    public static function for(User $user): array
    {
        $managers = app(OrgUnitService::class)->managersOfPerson($user->employeeIds());
        [$reachable, $unreachable] = $managers->partition(fn (Employee $employee): bool => CompanyEmail::status($employee->email) === CompanyEmail::CORPORATE);

        return ['reachable' => $reachable->values(), 'unreachable' => $unreachable->values()];
    }

    /**
     * @return Collection<int, Employee>
     */
    public static function reachable(User $user): Collection
    {
        return self::for($user)['reachable'];
    }
}

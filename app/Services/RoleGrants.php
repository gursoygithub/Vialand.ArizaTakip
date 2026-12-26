<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * Nobody gives away more than they have. Whoever may assign or edit roles
 * without being a super_admin works only with roles and rights they hold
 * themselves, and the super_admin role is out of their reach.
 */
class RoleGrants
{
    public static function superAdminRole(): string
    {
        return (string) config('filament-shield.super_admin.name', 'super_admin');
    }

    /**
     * @return Collection<int, Role>
     */
    public function grantable(?User $giver): Collection
    {
        $roles = Role::query()->with('permissions')->orderBy('name')->get();

        if ($giver === null || $giver->hasRole(self::superAdminRole())) {
            return $giver === null ? $roles->take(0) : $roles;
        }

        $own = $giver->getAllPermissions()->pluck('name');

        return $roles
            ->reject(fn (Role $role): bool => $role->name === self::superAdminRole() || $role->permissions->pluck('name')->diff($own)->isNotEmpty())
            ->values();
    }

    /**
     * Gives the person the chosen roles, leaving alone those the giver may
     * not decide about. The change is written to the history.
     *
     * @param  array<int, int|string>  $roleIds
     */
    public function sync(User $giver, User $person, array $roleIds): void
    {
        $grantable = $this->grantable($giver)->pluck('id');
        $before = $person->roles()->get();

        $keep = $before->pluck('id')->diff($grantable);
        $chosen = collect($roleIds)->map(fn ($id): int => (int) $id)->intersect($grantable);

        $person->syncRoles(Role::query()->whereKey($keep->merge($chosen)->unique()->all())->get());
        $after = $person->roles()->get();

        if ($before->pluck('id')->sort()->values()->all() !== $after->pluck('id')->sort()->values()->all()) {
            activity('users')
                ->performedOn($person)
                ->causedBy($giver)
                ->event('updated')
                ->withProperties([
                    'attributes' => ['roles' => $after->pluck('name')->sort()->implode(', ')],
                    'old' => ['roles' => $before->pluck('name')->sort()->implode(', ')],
                ])
                ->log('updated');
        }
    }

    /**
     * Rights in the list the giver does not hold.
     *
     * @param  iterable<int, string>  $permissions
     * @return Collection<int, string>
     */
    public function beyond(User $giver, iterable $permissions): Collection
    {
        return $giver->hasRole(self::superAdminRole())
            ? collect()
            : collect($permissions)->filter()->diff($giver->getAllPermissions()->pluck('name'))->values();
    }
}

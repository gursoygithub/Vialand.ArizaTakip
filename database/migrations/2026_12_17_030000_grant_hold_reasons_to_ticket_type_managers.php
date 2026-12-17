<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Bekleme Nedenleri is a new screen next to Talep Tipleri: whoever may
 * change ticket types gets it too, once. After this the Roles screen
 * decides (a later deploy never gives it back).
 */
return new class extends Migration
{
    private const PERMISSIONS = ['view_any_hold::reason', 'view_hold::reason', 'create_hold::reason', 'update_hold::reason'];

    public function up(): void
    {
        $permissions = collect(self::PERMISSIONS)->map(fn (string $name) => Permission::findOrCreate($name, 'web'));

        Role::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'update_ticket::type'))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Rights given are left to the Roles screen.
    }
};

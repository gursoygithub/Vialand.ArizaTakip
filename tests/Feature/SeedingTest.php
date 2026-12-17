<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The deploy's "Roller, yetkiler ve SA" step on a running system: a new
 * special right arrives while roles and accounts already exist.
 */
class SeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_special_right_is_added_to_a_running_system(): void
    {
        config(['app.admin.username' => 'sa', 'app.admin.password' => 'Gizli-Parola-123!', 'app.admin.email' => 'sa@example.com']);
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Ekip Amiri', 'web'));
        Permission::query()->where('name', 'ticket.approval.override')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(Permission::query()->where('name', 'ticket.approval.override')->exists());
        $this->assertTrue(Role::findByName('super_admin', 'web')->hasPermissionTo('ticket.approval.override'));
        $this->assertTrue(Role::findByName('super_admin', 'web')->hasPermissionTo('view_any_hold::reason'));
    }
}

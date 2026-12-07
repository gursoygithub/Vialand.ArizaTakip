<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * On a first install everybody may open requests and see their own; what
 * an admin later changes on the Roles screen survives every deploy.
 */
class DefaultRolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_default_role_can_open_and_see_requests_but_not_everything(): void
    {
        $this->seed(PermissionSeeder::class);

        $role = Role::findByName('default');
        $this->assertTrue($role->hasPermissionTo('view_any_team::ticket'));
        $this->assertTrue($role->hasPermissionTo('view_team::ticket'));
        $this->assertTrue($role->hasPermissionTo('create_team::ticket'));
        $this->assertFalse($role->hasPermissionTo('ticket.view.all'));
        $this->assertFalse($role->hasPermissionTo('ticket.view.company'));
    }

    public function test_changes_made_on_the_roles_screen_survive_the_next_deploy(): void
    {
        $this->seed(PermissionSeeder::class);
        Role::findByName('default')->revokePermissionTo('create_team::ticket');

        $this->seed(PermissionSeeder::class);

        $this->assertFalse(Role::findByName('default')->fresh()->hasPermissionTo('create_team::ticket'));
    }
}

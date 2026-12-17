<?php

namespace Tests\Feature;

use App\Filament\Resources\RoleResource;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kullanıcı Yönetimi › Roller shows the special rights in plain Turkish,
 * with their code kept underneath for reference.
 */
class RolePermissionLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_special_rights_read_in_turkish_with_their_code(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        $this->assertSame('Yönetici müdahalesi', RoleResource::getCustomPermissionOptions()['ticket.approval.override']);
        $this->assertSame('Yedek onaycı', RoleResource::getCustomPermissionOptions()['ticket.approval.fallback']);

        Livewire::test(EditRole::class, ['record' => Role::findByName('default', 'web')->getKey()])
            ->assertSee(['Özel yetkiler', 'Yönetici müdahalesi', 'ticket.approval.override', 'Vekalet verebilme']);
    }

    public function test_every_special_right_has_a_turkish_name(): void
    {
        $this->seed(PermissionSeeder::class);

        foreach (array_keys(RoleResource::getCustomPermissionOptions()) as $permission) {
            $this->assertNotSame(str($permission)->headline()->toString(), RoleResource::permissionLabel($permission), "{$permission} has no Turkish name");
        }
    }
}

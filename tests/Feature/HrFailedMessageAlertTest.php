<?php

namespace Tests\Feature;

use App\Enums\UserStatusEnum;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Support\SystemAlerts;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A personnel message that could not be processed is set aside so the feed
 * keeps flowing; the users holding the system alerts permission are told about it once.
 */
class HrFailedMessageAlertTest extends TestCase
{
    use RefreshDatabase;

    private function failedMessage(string $error = 'Mesaj geçerli JSON değil.'): int
    {
        return DB::table('hr_failed_messages')->insertGetId([
            'topic' => 'gys.hr.dev.personnel.v1',
            'error' => $error,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(array $attributes = []): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::ACTIVE, ...$attributes]);
        $role = Role::findOrCreate('BT Operasyon', 'web');
        $role->givePermissionTo(Permission::findOrCreate(SystemAlerts::PERMISSION, 'web'));
        $user->assignRole($role);

        return $user;
    }

    public function test_new_failed_messages_are_reported_to_alert_recipients_once(): void
    {
        Mail::fake();
        $admin = $this->admin(['email' => 'sa@gursoygrup.com.tr']);
        $bystander = User::factory()->create(['status' => UserStatusEnum::ACTIVE]);
        $bystander->assignRole(Role::findOrCreate('manager', 'web'));
        $this->failedMessage();
        $this->failedMessage('eventId, occurredAt veya data.personnelId eksik/geçersiz.');

        $this->artisan('hr:maintain-personnel')
            ->expectsOutputToContain('bildirilen hatalı mesaj: 2')
            ->assertExitCode(0);

        $this->assertSame(1, $admin->notifications()->count());
        $this->assertStringContainsString('2 mesaj işlenemedi', $admin->notifications()->first()->data['title']);
        $this->assertSame(0, $bystander->notifications()->count());
        $this->assertSame(0, DB::table('hr_failed_messages')->whereNull('alerted_at')->count());

        $this->artisan('hr:maintain-personnel')
            ->expectsOutputToContain('bildirilen hatalı mesaj: 0')
            ->assertExitCode(0);

        $this->assertSame(1, $admin->notifications()->count(), 'no repeat for the same messages');
    }

    public function test_super_admin_receives_alerts_after_the_install_seeder(): void
    {
        Mail::fake();
        $this->seed(PermissionSeeder::class);
        $superAdmin = User::factory()->create(['status' => UserStatusEnum::ACTIVE]);
        $superAdmin->assignRole('super_admin');
        $manager = User::factory()->create(['status' => UserStatusEnum::ACTIVE]);
        $manager->assignRole('manager');
        $this->failedMessage();

        $this->artisan('hr:maintain-personnel')->assertExitCode(0);

        $this->assertSame(1, $superAdmin->notifications()->count());
        $this->assertSame(0, $manager->notifications()->count(), 'only the roles given the permission');
    }

    public function test_inactive_recipients_are_not_told(): void
    {
        Mail::fake();
        $inactive = $this->admin(['status' => UserStatusEnum::INACTIVE]);
        $this->failedMessage();

        $this->artisan('hr:maintain-personnel')->assertExitCode(0);

        $this->assertSame(0, $inactive->notifications()->count());
        $this->assertSame(0, DB::table('hr_failed_messages')->whereNull('alerted_at')->count());
    }

    public function test_nothing_is_sent_without_failed_messages(): void
    {
        Mail::fake();
        $admin = $this->admin();

        $this->artisan('hr:maintain-personnel')
            ->expectsOutputToContain('bildirilen hatalı mesaj: 0')
            ->assertExitCode(0);

        $this->assertSame(0, $admin->notifications()->count());
    }
}

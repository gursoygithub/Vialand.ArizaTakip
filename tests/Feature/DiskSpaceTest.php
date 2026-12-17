<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DiskSpace;
use App\Support\SystemAlerts;
use Database\Seeders\PermissionSeeder;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A full disk stopped MySQL on 17.12.2026: the administrators hear past
 * 90 %, once a day.
 */
class DiskSpaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_usage_is_read_from_the_disk_the_site_runs_on(): void
    {
        $usage = DiskSpace::usage();

        $this->assertGreaterThan(0, $usage['total_gb']);
        $this->assertGreaterThanOrEqual(0, $usage['percent']);
        $this->assertLessThanOrEqual(100, $usage['percent']);
    }

    public function test_administrators_hear_once_a_day_past_the_alert_line(): void
    {
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->givePermissionTo(SystemAlerts::PERMISSION);

        $this->assertFalse(DiskSpace::alertIfLow(['percent' => 80, 'free_gb' => 40.0, 'total_gb' => 200.0]));
        $this->assertTrue(DiskSpace::alertIfLow(['percent' => 92, 'free_gb' => 16.0, 'total_gb' => 200.0]));
        $this->assertFalse(DiskSpace::alertIfLow(['percent' => 93, 'free_gb' => 14.0, 'total_gb' => 200.0]));
        Notification::assertSentTo($admin, DatabaseNotification::class);

        $this->travel(25)->hours();
        $this->assertTrue(DiskSpace::alertIfLow(['percent' => 94, 'free_gb' => 12.0, 'total_gb' => 200.0]));
    }
}

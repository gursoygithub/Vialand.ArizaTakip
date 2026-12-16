<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * system:prune keeps the growing tables small and leaves recent rows alone.
 */
class PruneOldDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_rows_go_and_recent_ones_stay(): void
    {
        $user = User::factory()->create();
        $notice = fn (string $created, ?string $read): array => ['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{}', 'read_at' => $read, 'created_at' => $created, 'updated_at' => $created];

        DB::table('activity_log')->insert([
            ['log_name' => 'x', 'description' => 'eski', 'created_at' => now()->subDays(200), 'updated_at' => now()],
            ['log_name' => 'x', 'description' => 'yeni', 'created_at' => now()->subDays(10), 'updated_at' => now()],
        ]);
        DB::table('notifications')->insert([
            $notice(now()->subDays(100), now()->subDays(95)),   // read long ago
            $notice(now()->subDays(100), null),                  // unread, kept
            $notice(now()->subDays(200), null),                  // very old
            $notice(now()->subDays(5), now()->subDays(4)),
        ]);
        $day = ['personnel_id' => (string) Str::uuid(), 'company_external_id' => (string) Str::uuid(), 'is_working_day' => true, 'is_on_leave' => false, 'is_holiday' => false];
        DB::table('work_calendar_days')->insert([$day + ['date' => now()->subDays(200)->toDateString()], $day + ['date' => now()->toDateString()]]);

        $this->artisan('system:prune')->assertSuccessful();

        $this->assertFalse(DB::table('activity_log')->where('description', 'eski')->exists());
        $this->assertTrue(DB::table('activity_log')->where('description', 'yeni')->exists());
        $this->assertSame(2, DB::table('notifications')->count());
        $this->assertSame(1, DB::table('work_calendar_days')->count());
    }
}

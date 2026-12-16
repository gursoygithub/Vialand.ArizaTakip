<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The change history never holds TC numbers or password hashes, HR updates
 * that change nothing visible leave no record, and older records are
 * cleaned by activitylog:scrub.
 */
class ActivityLogPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_records_never_hold_tc_or_password(): void
    {
        $employee = Employee::factory()->create(['tc_no' => '12345678901', 'status' => ActiveStatusEnum::ACTIVE]);
        $user = User::factory()->create(['tc_no' => '12345678901']);
        $user->refresh()->update(['password' => 'yeni-parola-123']);

        $json = Activity::query()->pluck('properties')->map(fn ($properties): string => json_encode($properties))->implode(' ');

        $this->assertStringNotContainsString('12345678901', $json);
        $this->assertStringNotContainsString('"password"', $json);
        $this->assertStringNotContainsString('remember_token', $json);
        $this->assertSame(0, Activity::query()->where('subject_type', User::class)->where('event', 'updated')->count(), 'a password change alone leaves no record');
        $this->assertSame($employee->name, Activity::query()->where('subject_type', Employee::class)->where('event', 'created')->first()->properties['attributes']['name']);
    }

    public function test_an_hr_update_that_changes_nothing_visible_leaves_no_record(): void
    {
        $employee = Employee::factory()->create(['status' => ActiveStatusEnum::ACTIVE]);
        $before = Activity::query()->count();

        $employee->update(['hr_event_at' => now(), 'employments' => [['id' => 1]]]);
        $this->assertSame($before, Activity::query()->count());

        $employee->update(['title' => 'Uzman']);
        $this->assertSame(['title' => 'Uzman'], Activity::query()->latest('id')->first()->properties['attributes']);
    }

    public function test_older_records_are_cleaned_and_a_dry_run_changes_nothing(): void
    {
        $employee = Employee::factory()->create(['status' => ActiveStatusEnum::ACTIVE]);
        $user = User::factory()->create();
        DB::table('activity_log')->delete();
        $row = fn (string $type, int $id, string $event, array $properties): int => DB::table('activity_log')->insertGetId([
            'log_name' => 'default', 'description' => $event, 'event' => $event, 'subject_type' => $type, 'subject_id' => $id,
            'properties' => json_encode($properties), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $created = $row(Employee::class, $employee->id, 'created', ['attributes' => ['name' => 'Ali', 'tc_no' => '12345678901', 'updated_at' => '2026-12-01']]);
        $noise = $row(Employee::class, $employee->id, 'updated', ['attributes' => ['updated_at' => '2026-12-02', 'hr_event_at' => 'x'], 'old' => ['updated_at' => '2026-12-01', 'hr_event_at' => 'y']]);
        $password = $row(User::class, $user->id, 'updated', ['attributes' => ['password' => 'hash', 'name' => 'Ali'], 'old' => ['password' => 'eski', 'name' => 'Veli']]);
        $untouched = $row(Employee::class, $employee->id, 'updated', ['attributes' => ['title' => 'Uzman'], 'old' => ['title' => null]]);

        $this->artisan('activitylog:scrub --dry-run')->expectsOutputToContain('Deneme')->assertSuccessful();
        $this->assertStringContainsString('12345678901', (string) DB::table('activity_log')->where('id', $created)->value('properties'));

        $this->artisan('activitylog:scrub')->assertSuccessful();

        $this->assertSame(['name' => 'Ali'], json_decode(DB::table('activity_log')->where('id', $created)->value('properties'), true)['attributes']);
        $this->assertFalse(DB::table('activity_log')->where('id', $noise)->exists());
        $this->assertSame(['attributes' => ['name' => 'Ali'], 'old' => ['name' => 'Veli']], json_decode(DB::table('activity_log')->where('id', $password)->value('properties'), true));
        $this->assertSame(['title' => 'Uzman'], json_decode(DB::table('activity_log')->where('id', $untouched)->value('properties'), true)['attributes']);
    }
}

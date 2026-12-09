<?php

namespace Tests\Feature;

use App\Models\Holiday;
use Database\Seeders\HolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The install loads the official holidays, religious ones included, and
 * never undoes what an admin changed in the panel afterwards.
 */
class HolidaySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_loads_the_2027_holidays_with_the_religious_ones(): void
    {
        $this->seed(HolidaySeeder::class);

        $this->assertSame(13, Holiday::query()->whereYear('date', 2027)->count());

        foreach (['2027-03-09', '2027-03-10', '2027-03-11', '2027-05-16', '2027-05-17', '2027-05-18', '2027-05-19'] as $date) {
            $this->assertTrue(Holiday::query()->whereDate('date', $date)->exists(), $date);
        }

        $this->assertFalse(Holiday::query()->whereDate('date', '2027-03-08')->exists(), 'half-day eve is not a full holiday');
    }

    public function test_running_again_keeps_what_the_admin_changed(): void
    {
        $this->seed(HolidaySeeder::class);

        Holiday::query()->whereDate('date', '2027-01-01')->delete();
        Holiday::query()->whereDate('date', '2027-10-29')->update(['name' => 'Cumhuriyet Bayramı (değişti)']);

        $this->seed(HolidaySeeder::class);

        $this->assertSame(12, Holiday::query()->whereYear('date', 2027)->count());
        $this->assertFalse(Holiday::query()->whereDate('date', '2027-01-01')->exists());
        $this->assertSame('Cumhuriyet Bayramı (değişti)', Holiday::query()->whereDate('date', '2027-10-29')->value('name'));
    }

    public function test_a_year_already_entered_by_hand_is_left_alone(): void
    {
        Holiday::query()->create(['date' => '2027-04-23', 'name' => 'Elle girildi']);

        $this->seed(HolidaySeeder::class);

        $this->assertSame(1, Holiday::query()->whereYear('date', 2027)->count());
    }
}

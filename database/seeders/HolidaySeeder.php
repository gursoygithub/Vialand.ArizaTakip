<?php

namespace Database\Seeders;

use App\Models\Holiday;
use Illuminate\Database\Seeder;

/**
 * Official public holidays of the years the system is set up for. A year is
 * loaded only while it has no holiday at all, so what an admin later edits
 * or deletes in the panel is never brought back. Half-day eves (arife) are
 * left out: a holiday covers a whole day.
 */
class HolidaySeeder extends Seeder
{
    /**
     * Year => [date => name]. Religious holidays from the Diyanet 2027
     * calendar.
     *
     * @var array<int, array<string, string>>
     */
    public const HOLIDAYS = [
        2027 => [
            '2027-01-01' => 'Yılbaşı',
            '2027-03-09' => 'Ramazan Bayramı 1. Gün',
            '2027-03-10' => 'Ramazan Bayramı 2. Gün',
            '2027-03-11' => 'Ramazan Bayramı 3. Gün',
            '2027-04-23' => 'Ulusal Egemenlik ve Çocuk Bayramı',
            '2027-05-01' => 'Emek ve Dayanışma Günü',
            '2027-05-16' => 'Kurban Bayramı 1. Gün',
            '2027-05-17' => 'Kurban Bayramı 2. Gün',
            '2027-05-18' => 'Kurban Bayramı 3. Gün',
            '2027-05-19' => 'Kurban Bayramı 4. Gün · Atatürk\'ü Anma, Gençlik ve Spor Bayramı',
            '2027-07-15' => 'Demokrasi ve Millî Birlik Günü',
            '2027-08-30' => 'Zafer Bayramı',
            '2027-10-29' => 'Cumhuriyet Bayramı',
        ],
    ];

    public function run(): void
    {
        foreach (self::HOLIDAYS as $year => $holidays) {
            if (Holiday::query()->whereYear('date', $year)->exists()) {
                continue;
            }

            foreach ($holidays as $date => $name) {
                Holiday::query()->create(['date' => $date, 'name' => $name]);
            }
        }
    }
}

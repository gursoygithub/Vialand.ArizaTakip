<?php

namespace Database\Seeders;

use App\Enums\ActiveStatusEnum;
use App\Models\Area;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Demo bölge/lokasyon for the companies of the demo supervisors, so the
 * company-grouped pickers can be tried. Names repeat across companies on
 * purpose ("Merkez Ofis", "Depo"). Idempotent; touches no person and sends
 * no notification. Separate from DemoRequestModelSeeder so running it does
 * not reset request type settings changed in the panel.
 *
 * php artisan db:seed --class=DemoAreasSeeder
 */
class DemoAreasSeeder extends Seeder
{
    /**
     * Area => locations, for every company.
     *
     * @var array<string, array<int, string>>
     */
    private const SHARED = [
        'Merkez Ofis' => ['Muhasebe', 'Bilgi İşlem Odası', 'Toplantı Salonu'],
        'Depo' => ['Mal Kabul', 'Raf Alanı'],
    ];

    /**
     * Company-specific areas, keyed by the demo supervisor of that company.
     *
     * @var array<string, array<string, array<int, string>>>
     */
    private const OWN = [
        'MAHAMOUD BRAHIM ADOUM' => ['Tema Park' => ['Ana Giriş', 'Oyun Alanı', 'Otopark']],
        'KEMAL MURAT DERVENT' => ['Maden Sahası' => ['Ocak', 'Kantar']],
        'YUNUS BEL' => ['Fabrika' => ['Fırın', 'Şarj Holü', 'Bakım Atölyesi']],
    ];

    public function run(): void
    {
        $admin = User::withoutGlobalScopes()->where('username', config('app.admin.username'))->firstOrFail();
        $created = 0;

        foreach (self::OWN as $person => $own) {
            $companyId = Employee::query()->where('status', ActiveStatusEnum::ACTIVE)->where('name', $person)->value('company_id');

            if ($companyId === null) {
                throw new RuntimeException("Demo: \"{$person}\" ya da şirketi bulunamadı.");
            }

            foreach (self::SHARED + $own as $areaName => $locations) {
                $area = Area::query()->firstOrCreate(
                    ['company_id' => $companyId, 'name' => $areaName],
                    ['status' => ActiveStatusEnum::ACTIVE, 'created_by' => $admin->id],
                );

                foreach ($locations as $location) {
                    $created += $area->subAreas()->firstOrCreate(['name' => $location], ['created_by' => $admin->id])->wasRecentlyCreated ? 1 : 0;
                }
            }
        }

        $this->command?->info('Demo bölge/lokasyon hazır: '.Area::query()->count().' bölge, '.$created.' yeni lokasyon.');
    }
}

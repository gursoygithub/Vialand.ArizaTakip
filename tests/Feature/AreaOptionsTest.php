<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Models\Area;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Support\AreaOptions;
use Database\Seeders\DemoAreasSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every company has its own areas and names repeat, so pickers group them
 * by company, the requester's own first.
 */
class AreaOptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_areas_are_grouped_by_company_with_the_given_one_first(): void
    {
        $vialand = Company::factory()->create(['name' => 'VİALAND']);
        $ferro = Company::factory()->create(['name' => 'BG FERROKROM']);
        $vDepo = Area::factory()->create(['company_id' => $vialand->id, 'name' => 'Depo', 'status' => ActiveStatusEnum::ACTIVE]);
        $fDepo = Area::factory()->create(['company_id' => $ferro->id, 'name' => 'Depo', 'status' => ActiveStatusEnum::ACTIVE]);
        $fOfis = Area::factory()->create(['company_id' => $ferro->id, 'name' => 'Ofis', 'status' => ActiveStatusEnum::ACTIVE]);
        $closed = Area::factory()->create(['company_id' => $vialand->id, 'name' => 'Eski Bina', 'status' => ActiveStatusEnum::INACTIVE]);

        $groups = AreaOptions::grouped($vialand->id);

        $this->assertSame(['VİALAND', 'BG FERROKROM'], array_keys($groups), 'own company first');
        $this->assertSame([$vDepo->id => 'Depo'], $groups['VİALAND']);
        $this->assertSame([$fDepo->id => 'Depo', $fOfis->id => 'Ofis'], $groups['BG FERROKROM']);

        $this->assertSame(['BG FERROKROM', 'VİALAND'], array_keys(AreaOptions::grouped()), 'by name without a preference');
        $this->assertArrayHasKey($closed->id, AreaOptions::grouped($vialand->id, [$closed->id])['VİALAND'], 'an area already on the request stays listed');
    }

    public function test_demo_areas_go_to_the_demo_supervisors_companies_and_can_run_twice(): void
    {
        User::factory()->create(['username' => config('app.admin.username')]);

        foreach (['KEMAL MURAT DERVENT' => 'BG MADEN', 'YUNUS BEL' => 'BG FERROKROM', 'MAHAMOUD BRAHIM ADOUM' => 'VİALAND'] as $person => $companyName) {
            $company = Company::factory()->create(['name' => $companyName]);
            Employee::factory()->create(['name' => $person, 'company_id' => $company->id, 'status' => ActiveStatusEnum::ACTIVE]);
        }

        $this->seed(DemoAreasSeeder::class);
        $this->seed(DemoAreasSeeder::class);

        $this->assertSame(9, Area::query()->count(), '3 companies x (2 shared + 1 own)');
        $this->assertSame(3, Area::query()->where('name', 'Depo')->count(), 'same name in every company');
        $this->assertSame(['Ana Giriş', 'Oyun Alanı', 'Otopark'], Area::query()->where('name', 'Tema Park')->sole()->subAreas()->orderBy('id')->pluck('name')->all());
        $this->assertSame(['BG FERROKROM', 'BG MADEN', 'VİALAND'], array_keys(AreaOptions::grouped()));
    }
}

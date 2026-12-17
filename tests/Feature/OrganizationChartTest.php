<?php

namespace Tests\Feature;

use App\Filament\Pages\OrganizationChart;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\User;
use App\Services\OrgUnitService;
use App\Support\CompanyEmail;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Kullanıcı Yönetimi › Organizasyon Şeması: HR's units as a chart with
 * their managers and teams, the people of a unit, and a person's first-
 * and second-degree managers.
 */
class OrganizationChartTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $top;

    private OrgUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->top = $this->unit('GENEL MÜDÜRLÜK');
        $this->unit = $this->unit('BİLGİ İŞLEM', $this->top);
    }

    private function unit(string $name, ?OrgUnit $parent = null): OrgUnit
    {
        return OrgUnit::create(['node_id' => (string) Str::uuid(), 'parent_node_id' => $parent?->node_id, 'name' => $name, 'hr_event_at' => '2026-12-01 10:00:00.000000']);
    }

    private function person(OrgUnit $unit, string $name, bool $manager = false): Employee
    {
        return Employee::factory()->create(['name' => $name, 'email' => Str::uuid().'@'.CompanyEmail::domains()[0], 'organization_assignments' => [
            ['organizationNodeId' => $unit->node_id, 'isManager' => $manager, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);
    }

    private function viewer(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('page_OrganizationChart', 'web'));

        return $user;
    }

    public function test_the_chart_shows_units_managers_counts_and_teams(): void
    {
        $this->person($this->top, 'MEHMET DİREKTÖR', true);
        $this->person($this->unit, 'AYŞE ŞEF', true);
        $this->person($this->unit, 'ALİ TEKNİSYEN');
        Team::factory()->create(['name' => 'BT Sistem Destek'])->units()->attach($this->unit->id);

        $chart = app(OrgUnitService::class)->chart();

        $this->assertCount(1, $chart);
        $this->assertSame('GENEL MÜDÜRLÜK', $chart[0]['name']);
        $this->assertSame(['MEHMET DİREKTÖR'], $chart[0]['managers']);
        $this->assertSame(3, $chart[0]['total']);
        $this->assertSame(['AYŞE ŞEF'], $chart[0]['children'][0]['managers']);
        $this->assertSame(2, $chart[0]['children'][0]['people']);
        $this->assertSame(['BT Sistem Destek'], $chart[0]['children'][0]['teams']);
    }

    public function test_the_page_lists_a_units_people_and_a_persons_managers(): void
    {
        $this->person($this->top, 'MEHMET DİREKTÖR', true);
        $this->person($this->unit, 'AYŞE ŞEF', true);
        $tech = $this->person($this->unit, 'ALİ TEKNİSYEN');
        $this->actingAs($this->viewer());

        Livewire::test(OrganizationChart::class)
            ->assertSee(['GENEL MÜDÜRLÜK', 'BİLGİ İŞLEM', 'AYŞE ŞEF'])
            ->call('selectUnit', $this->unit->node_id)
            ->assertSee('ALİ TEKNİSYEN')
            ->set('personSearch', 'ALİ TEK')
            ->assertSee('ALİ TEKNİSYEN')
            ->call('selectPerson', $tech->id)
            ->assertSee([__('ui.org_approver_level', ['level' => 1]), 'AYŞE ŞEF', __('ui.org_approver_level', ['level' => 2]), 'MEHMET DİREKTÖR']);
    }

    public function test_the_head_of_a_unit_reports_to_the_unit_above(): void
    {
        $this->person($this->top, 'MEHMET DİREKTÖR', true);
        $head = $this->person($this->unit, 'AYŞE ŞEF', true);

        $chain = app(OrgUnitService::class)->managerChain($head);

        $this->assertSame(['MEHMET DİREKTÖR'], $chain[1]->pluck('name')->all());
        $this->assertArrayNotHasKey(2, $chain);
    }

    public function test_only_permitted_people_open_the_page(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertFalse(OrganizationChart::canAccess());
    }
}

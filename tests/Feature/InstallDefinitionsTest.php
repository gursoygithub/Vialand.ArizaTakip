<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskStatusEnum;
use App\Models\Area;
use App\Models\Company;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\SubArea;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Support\CompanyEmail;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * definitions:install — the types, teams and park locations the system
 * starts with.
 */
class InstallDefinitionsTest extends TestCase
{
    use RefreshDatabase;

    private const ELECTRIC_UNIT = '01a1cde3-0b1e-7633-a1d0-a1d44e59a80a';

    private const SUPERVISORS = ['GÜVEN KILIÇ', 'MESUT GÜNDOĞAN', 'BAYRAM AKTAŞ', 'HÜSEYİN ALP AKSU', 'TOKAY PARTLAK', 'NÜLİFER YAYLAGÜL ÖZÇELİK', 'FATİH MEYDAN', 'HALİM SEDEF', 'AHMET KOCAALİ', 'ERTAN GÜZELSU', 'VEDAT TEZCAN', 'YAHYA AKGÜN', 'MUAMMER KÜLCÜ', 'TARIK GÖZERİ', 'FERHAT GÜNEY', 'EREN ÖZYURT', 'ANIL HEKİMOĞLU', 'HÜSEYİN TÖREMEN', 'FATİH SÖYLER'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        User::factory()->create(['username' => config('app.admin.username')])->assignRole('super_admin');
        Company::factory()->create(['name' => 'VIALAND EĞLENCE']);
        Company::factory()->create(['name' => 'MEGA AVM']);

        foreach (self::SUPERVISORS as $name) {
            $this->person($name);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $assignments
     */
    private function person(string $name, array $assignments = []): Employee
    {
        return Employee::factory()->create([
            'name' => $name,
            'email' => Str::uuid().'@'.CompanyEmail::domains()[0],
            'organization_assignments' => $assignments,
        ]);
    }

    public function test_installs_types_teams_and_locations(): void
    {
        $this->artisan('definitions:install')->assertSuccessful();

        $park = TicketType::firstWhere('name', 'Tema Park Teknik Arıza');
        $this->assertSame(LocationRequirementEnum::Required, $park->location_requirement);
        $this->assertSame(14, $park->topics()->count());
        $this->assertSame(['AVM Teknik Arıza', 'BT Destek', 'Tema Park Teknik Arıza'], TicketType::orderBy('name')->pluck('name')->all());

        $this->assertSame(15, Team::count());
        $electric = Team::firstWhere('name', 'Tema Park Elektrik');
        $this->assertSame('MESUT GÜNDOĞAN', $electric->supervisor->name);
        $this->assertTrue($electric->ticketType->is($park));
        $this->assertSame(WorkCalendar::STANDARD, $electric->workCalendar->name);
        $this->assertTrue($electric->include_sub_units);
        $this->assertCount(4, $electric->slaPolicies);

        $this->assertEqualsCanonicalizing(['MUAMMER KÜLCÜ', 'FERHAT GÜNEY'], Team::firstWhere('name', 'Venezia AVM Mekanik')->members()->pluck('name')->all());

        $vialand = Company::firstWhere('name', 'VIALAND EĞLENCE');
        $this->assertSame(11, Area::where('company_id', $vialand->id)->count());
        $this->assertTrue(SubArea::where('name', 'Çılgın Nehir')->exists());
        $this->assertSame(2, Area::where('company_id', Company::firstWhere('name', 'MEGA AVM')->id)->count());
    }

    public function test_teams_without_a_calendar_get_the_fallback_and_others_keep_theirs(): void
    {
        $own = WorkCalendar::factory()->create(['name' => 'Park mesaisi']);
        $kept = Team::factory()->create(['work_calendar_id' => $own->id]);
        $bare = Team::factory()->create();
        $bare->update(['work_calendar_id' => null]);
        $closed = Team::factory()->create(['is_active' => false]);
        $closed->update(['work_calendar_id' => null]);

        $this->artisan('teams:fallback-calendar')->assertSuccessful();
        $this->artisan('teams:fallback-calendar')->expectsOutputToContain('değişiklik yapılmadı')->assertSuccessful();

        $calendar = $bare->fresh()->workCalendar;
        $this->assertSame(WorkCalendar::STANDARD, $calendar->name);
        $this->assertSame(['start' => '08:30', 'end' => '18:00'], $calendar->hoursFor(5));
        $this->assertNull($calendar->hoursFor(6));
        $this->assertTrue($calendar->observes_holidays);
        $this->assertSame($own->id, $kept->fresh()->work_calendar_id);
        $this->assertNull($closed->fresh()->work_calendar_id);
        $this->assertSame(1, WorkCalendar::where('name', WorkCalendar::STANDARD)->count());
    }

    public function test_hr_unit_people_join_the_team(): void
    {
        OrgUnit::create(['node_id' => self::ELECTRIC_UNIT, 'name' => 'PARK ELEKTRİK MÜDÜRLÜĞÜ', 'hr_event_at' => '2026-12-01 10:00:00.000000']);
        $chief = $this->person('ELEKTRİK ŞEFİ', [['organizationNodeId' => self::ELECTRIC_UNIT, 'isManager' => true, 'startDate' => '2020-01-01']]);

        $this->artisan('definitions:install')->assertSuccessful();

        $this->assertSame([$chief->id], Team::firstWhere('name', 'Tema Park Elektrik')->members()->pluck('employees.id')->all());
    }

    public function test_repeating_changes_nothing_an_admin_set(): void
    {
        $this->artisan('definitions:install')->assertSuccessful();
        $team = Team::firstWhere('name', 'Tema Park Peyzaj');
        $other = $this->person('BAŞKA AMİR');
        $team->update(['supervisor_employee_id' => $other->id]);
        $counts = [TicketType::count(), Team::count(), Area::count(), SubArea::count(), DB::table('ticket_topics')->count()];

        $this->artisan('definitions:install')->assertSuccessful();

        $this->assertSame($counts, [TicketType::count(), Team::count(), Area::count(), SubArea::count(), DB::table('ticket_topics')->count()]);
        $this->assertSame($other->id, $team->fresh()->supervisor_employee_id);
    }

    public function test_a_team_without_its_supervisor_is_left_out_and_reported(): void
    {
        Employee::where('name', 'TOKAY PARTLAK')->update(['status' => ActiveStatusEnum::INACTIVE]);

        $this->artisan('definitions:install')
            ->expectsOutputToContain('Tema Park Ünite Bakımı kurulmadı')
            ->assertSuccessful();

        $this->assertFalse(Team::where('name', 'Tema Park Ünite Bakımı')->exists());
        $this->assertSame(14, Team::count());
    }

    public function test_examples_are_retired_only_when_asked(): void
    {
        $example = Team::factory()->create(['name' => 'Örnek Ekip']);

        $this->artisan('definitions:install')->assertSuccessful();
        $this->assertTrue($example->fresh()->is_active);

        $this->artisan('definitions:install --retire-others')->assertSuccessful();
        $this->assertFalse($example->fresh()->is_active);
        $this->assertFalse($example->ticketType->fresh()->is_active);
        $this->assertTrue(Team::firstWhere('name', 'BT Sistem Destek')->is_active);
    }

    public function test_an_example_with_unfinished_requests_stays_on_and_is_reported(): void
    {
        $example = Team::factory()->create(['name' => 'Örnek Ekip']);
        Ticket::factory()->create(['team_id' => $example->id, 'status' => TaskStatusEnum::OPEN]);

        $this->artisan('definitions:install --retire-others')
            ->expectsOutputToContain('Örnek Ekip pasife alınmadı')
            ->assertSuccessful();

        $this->assertTrue($example->fresh()->is_active);
    }
}

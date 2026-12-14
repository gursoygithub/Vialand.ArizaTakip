<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamResource\Pages\EditTeam;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Services\OrgUnitService;
use App\Support\CompanyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Concerns\GrantsShieldPermissions;
use Tests\TestCase;

/**
 * Teams that take their members from HR's organization units.
 */
class TeamOrgUnitsTest extends TestCase
{
    use GrantsShieldPermissions, RefreshDatabase;

    private const TENANT = '0b8f6a3e-1d2c-4e5f-9a8b-7c6d5e4f3a21';

    private OrgUnit $top;

    private OrgUnit $unit;

    private OrgUnit $sub;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hr.kafka.tenant_id' => self::TENANT]);
        $this->top = $this->unit('DİREKTÖRLÜK');
        $this->unit = $this->unit('SİSTEM DESTEK', $this->top);
        $this->sub = $this->unit('NETWORK', $this->unit);
        $this->team = Team::factory()->create();
        $this->team->members()->detach();
        $this->team->units()->sync([$this->unit->id]);
    }

    private function unit(string $name, ?OrgUnit $parent = null): OrgUnit
    {
        return OrgUnit::create(['node_id' => (string) Str::uuid(), 'parent_node_id' => $parent?->node_id, 'name' => $name, 'hr_event_at' => '2026-12-01 10:00:00.000000']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $assignment
     */
    private function person(OrgUnit $unit, bool $manager = false, array $attributes = [], array $assignment = []): Employee
    {
        return Employee::factory()->create(['email' => Str::uuid().'@'.CompanyEmail::domains()[0], 'organization_assignments' => [array_merge(
            ['organizationNodeId' => Str::upper($unit->node_id), 'isManager' => $manager, 'startDate' => '2020-01-01', 'endDate' => ''],
            $assignment,
        )], ...$attributes]);
    }

    /**
     * A fresh service: it keeps people and units for one request.
     */
    private function service(): OrgUnitService
    {
        $this->app->forgetScopedInstances();

        return app(OrgUnitService::class);
    }

    private function sync(): void
    {
        $this->service()->syncTeam($this->team->fresh());
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $envelope
     */
    private function event(array $data, array $envelope = []): string
    {
        return json_encode(array_merge([
            'eventId' => (string) Str::uuid(), 'eventType' => OrgUnitService::EVENT_TYPE, 'occurredAt' => '2026-12-05T08:00:00Z', 'tenantId' => self::TENANT,
            'data' => array_merge(['nodeId' => (string) Str::uuid(), 'name' => 'BİRİM', 'isActive' => true], $data),
        ], $envelope));
    }

    private function memberIds(): array
    {
        return DB::table('team_members')->where('team_id', $this->team->id)->pluck('employee_id')->all();
    }

    // ── The feed ────────────────────────────────────────────────────────

    public function test_feed_stores_the_newest_state_of_each_unit_and_passes_over_the_rest(): void
    {
        $id = (string) Str::uuid();

        $this->service()->apply([
            $this->event(['nodeId' => $id, 'name' => 'YENİ', 'parentId' => $this->top->node_id]),
            $this->event(['nodeId' => $id, 'name' => 'ESKİ'], ['occurredAt' => '2026-12-04T08:00:00Z']),
            $this->event(['name' => 'BAŞKA KİRACI'], ['tenantId' => (string) Str::uuid()]),
            $this->event(['name' => 'ROL'], ['eventType' => 'hr.role.changed.v1']),
            '{"employmentId":"x"}', 'bozuk', null,
        ]);

        $this->assertSame(4, OrgUnit::count());
        $this->assertSame('DİREKTÖRLÜK › YENİ', OrgUnit::firstWhere('node_id', $id)->path($this->service()->units()));

        // Read again from the start: nothing changes; an older state never wins.
        $this->assertSame(0, $this->service()->apply([$this->event(['nodeId' => $id, 'name' => 'ESKİ'], ['occurredAt' => '2026-12-04T08:00:00Z'])]));
        $this->assertSame(1, $this->service()->apply([$this->event(['nodeId' => $id, 'name' => 'YENİ', 'isActive' => false], ['occurredAt' => '2026-12-06T08:00:00Z'])]));
        $this->assertFalse(OrgUnit::firstWhere('node_id', $id)->is_active);
    }

    // ── Members ─────────────────────────────────────────────────────────

    public function test_members_follow_the_unit(): void
    {
        $stays = $this->person($this->unit);
        $leaves = $this->person($this->unit);
        $this->person($this->sub);
        $this->sync();
        $this->assertEqualsCanonicalizing([$stays->id, $leaves->id], $this->memberIds());

        $leaves->update(['organization_assignments' => []]);
        $joins = $this->person($this->unit);
        $this->sync();
        $this->assertEqualsCanonicalizing([$stays->id, $joins->id], $this->memberIds());
    }

    public function test_sub_units_count_only_when_asked_and_a_loop_does_not_hang(): void
    {
        $below = $this->person($this->sub);
        $this->top->update(['parent_node_id' => $this->sub->node_id]);

        $this->sync();
        $this->assertSame([], $this->memberIds());

        $this->team->update(['include_sub_units' => true]);
        $this->sync();
        $this->assertSame([$below->id], $this->memberIds());
    }

    public function test_people_who_left_ended_or_not_started_are_not_members(): void
    {
        $this->person($this->unit, attributes: ['status' => ActiveStatusEnum::INACTIVE]);
        $this->person($this->unit, assignment: ['endDate' => now()->subDay()->toDateString()]);
        $this->person($this->unit, assignment: ['startDate' => now()->addDay()->toDateString()]);
        $this->sync();

        $this->assertSame([], $this->memberIds());
    }

    public function test_people_without_a_company_email_join_too(): void
    {
        $person = $this->person($this->unit, attributes: ['email' => 'kisi@kurum-disi.invalid']);
        $this->sync();

        $this->assertSame([$person->id], $this->memberIds());
    }

    public function test_hand_picked_outsiders_stay_and_the_supervisor_is_not_listed(): void
    {
        $outsider = Employee::factory()->create();
        $this->team->members()->attach($outsider->id);
        $this->team->update(['supervisor_employee_id' => $this->person($this->unit, true)->id]);
        $this->sync();

        $this->assertSame([$outsider->id], $this->memberIds());
    }

    public function test_hand_picked_member_of_the_unit_leaves_with_it(): void
    {
        $insider = $this->person($this->unit, attributes: ['tc_no' => '11111111111']);
        $this->person($this->unit, attributes: ['tc_no' => '11111111111']);
        $this->person($this->sub);
        $this->team->members()->attach($insider->id);
        $this->sync();
        $this->assertSame([$insider->id], $this->memberIds());

        // Unlinking the units is not leaving: the hand pick stays.
        $this->team->units()->detach();
        $this->sync();
        $this->assertSame([$insider->id], $this->memberIds());

        $this->team->units()->attach($this->unit->id);
        $this->sync();
        Employee::where('tc_no', '11111111111')->update(['organization_assignments' => '[]']);
        $this->sync();
        $this->assertSame([], $this->memberIds());
    }

    public function test_open_work_stays_with_who_leaves_and_the_supervisor_is_told(): void
    {
        $member = $this->person($this->unit);
        $user = User::factory()->create(['email' => $this->team->supervisor->email, 'username' => 'amir']);
        $this->sync();
        $ticket = Ticket::factory()->create(['team_id' => $this->team->id, 'employee_id' => $member->id, 'status' => TaskStatusEnum::IN_PROGRESS]);

        $this->team->units()->detach();
        $this->service()->syncAllTeams();

        $this->assertSame([], $this->memberIds());
        $this->assertSame($member->id, $ticket->fresh()->employee_id);
        $this->assertSame(1, $user->notifications()->count());

        $this->service()->syncAllTeams();
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_a_gap_in_hr_data_empties_no_team(): void
    {
        $member = $this->person($this->unit);
        $this->sync();
        Employee::query()->update(['organization_assignments' => null]);
        $this->sync();

        $this->assertSame([$member->id], $this->memberIds());
    }

    public function test_manager_is_taken_from_the_nearest_unit_above(): void
    {
        $director = $this->person($this->top, true);
        $this->person($this->unit);
        $this->assertSame([$director->id], $this->service()->managersOf([$this->sub->id])->pluck('id')->all());

        $chief = $this->person($this->unit, true);
        $this->assertSame([$chief->id], $this->service()->managersOf([$this->sub->id])->pluck('id')->all());
    }

    // ── The screen ──────────────────────────────────────────────────────

    public function test_team_screen_previews_suggests_and_saves(): void
    {
        $this->actingAs($this->userWithResourcePermissions(['team']));
        $this->team->units()->detach();
        $manager = $this->person($this->unit, true, ['name' => 'Müdür Kişi']);
        $member = $this->person($this->unit, attributes: ['name' => 'Üye Kişi']);
        $manual = $this->person($this->sub);
        $this->team->members()->attach($manual->id);
        $this->app->forgetScopedInstances();

        Livewire::test(EditTeam::class, ['record' => $this->team->id])
            ->fillForm(['units' => [$this->unit->id]])
            ->assertSee('Üye Kişi')
            ->assertSee('Amir olarak seç: Müdür Kişi')
            ->fillForm(['supervisor_employee_id' => $manager->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing([$manual->id, $member->id], $this->memberIds());

        // Opened again, only the hand-picked member is in the picker; saving changes nothing.
        $this->app->forgetScopedInstances();
        Livewire::test(EditTeam::class, ['record' => $this->team->id])
            ->assertFormSet(['members' => [(string) $manual->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing([$manual->id, $member->id], $this->memberIds());
        $this->assertSame(Team::MEMBER_HR, DB::table('team_members')->where('employee_id', $member->id)->value('source'));
    }

    public function test_without_hr_units_the_screen_is_as_before(): void
    {
        $this->actingAs($this->userWithResourcePermissions(['team']));
        OrgUnit::query()->delete();

        Livewire::test(EditTeam::class, ['record' => $this->team->id])->assertDontSee(__('ui.team_units'));
    }

    public function test_command_does_nothing_until_the_topic_is_set(): void
    {
        config(['hr.kafka.events_topic' => null]);

        $this->artisan('hr:sync-units')->assertSuccessful();
    }
}

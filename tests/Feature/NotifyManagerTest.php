<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Filament\Resources\TeamTicketResource\Pages\CreateTeamTicket;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Services\FcmService;
use App\Services\OrgUnitService;
use App\Services\TicketWorkflowService;
use App\Support\CompanyEmail;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * "Yöneticimi bilgilendir" (the requester's HR managers join as CC) and the
 * last look before a request is opened.
 */
class NotifyManagerTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $top;

    private OrgUnit $unit;

    private TicketType $type;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull();
        });

        $this->top = $this->unit('DİREKTÖRLÜK');
        $this->unit = $this->unit('BİLGİ İŞLEM', $this->top);

        $this->type = TicketType::factory()->create([
            'name' => 'BT Destek',
            'location_requirement' => LocationRequirementEnum::Hidden,
            'form_fields' => [
                ['key' => 'topic', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Select->value, 'options' => ['Donanım', 'Yetki'], 'cc_required_options' => ['Yetki'], 'required' => true],
            ],
        ]);
        $this->team = Team::factory()->create(['ticket_type_id' => $this->type->id, 'name' => 'Sistem Destek']);
        $this->team->members()->attach($this->person($this->unit)->id);
    }

    private function unit(string $name, ?OrgUnit $parent = null): OrgUnit
    {
        return OrgUnit::create(['node_id' => (string) Str::uuid(), 'parent_node_id' => $parent?->node_id, 'name' => $name, 'hr_event_at' => '2026-12-01 10:00:00.000000']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(OrgUnit $unit, bool $manager = false, array $attributes = []): Employee
    {
        return Employee::factory()->create(array_merge([
            'email' => Str::uuid().'@'.CompanyEmail::domains()[0],
            'status' => ActiveStatusEnum::ACTIVE,
            'organization_assignments' => [['organizationNodeId' => Str::upper($unit->node_id), 'isManager' => $manager, 'startDate' => '2020-01-01', 'endDate' => '']],
        ], $attributes));
    }

    private function account(Employee $employee): User
    {
        $user = User::factory()->create(['email' => $employee->email, 'username' => 'u'.$employee->id]);
        $user->givePermissionTo(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket']);

        return $user;
    }

    /**
     * @return array<int, string>
     */
    private function managerNames(Employee $employee): array
    {
        $this->app->forgetScopedInstances();

        return app(OrgUnitService::class)->managersOfPerson([$employee->id])->pluck('name')->all();
    }

    // ── Who is the manager ──────────────────────────────────────────────

    public function test_manager_is_the_head_of_the_persons_unit(): void
    {
        $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $this->person($this->top, true, ['name' => 'DİREKTÖR']);

        $this->assertSame(['AYŞE ŞEF'], $this->managerNames($this->person($this->unit)));
    }

    public function test_head_of_the_unit_gets_the_manager_above_never_themselves(): void
    {
        $head = $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $this->person($this->top, true, ['name' => 'DİREKTÖR']);

        $this->assertSame(['DİREKTÖR'], $this->managerNames($head));
    }

    public function test_unit_without_manager_climbs_to_the_one_above(): void
    {
        $this->person($this->top, true, ['name' => 'DİREKTÖR']);

        $this->assertSame(['DİREKTÖR'], $this->managerNames($this->person($this->unit)));
    }

    public function test_nobody_above_means_no_manager(): void
    {
        $this->assertSame([], $this->managerNames($this->person($this->unit)));
    }

    public function test_ended_assignment_does_not_count(): void
    {
        $this->person($this->unit, true, ['name' => 'ESKİ ŞEF', 'organization_assignments' => [
            ['organizationNodeId' => $this->unit->node_id, 'isManager' => true, 'startDate' => '2020-01-01', 'endDate' => '2026-12-01'],
        ]]);
        $this->person($this->top, true, ['name' => 'DİREKTÖR']);

        $this->assertSame(['DİREKTÖR'], $this->managerNames($this->person($this->unit)));
    }

    public function test_person_in_two_units_gets_both_managers(): void
    {
        $other = $this->unit('MUHASEBE', $this->top);
        $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $this->person($other, true, ['name' => 'MEHMET ŞEF']);
        $person = $this->person($this->unit, false, ['organization_assignments' => [
            ['organizationNodeId' => $this->unit->node_id, 'isManager' => false, 'startDate' => '2020-01-01', 'endDate' => ''],
            ['organizationNodeId' => $other->node_id, 'isManager' => false, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);

        $this->assertSame(['AYŞE ŞEF', 'MEHMET ŞEF'], $this->managerNames($person));
    }

    // ── Opening ─────────────────────────────────────────────────────────

    public function test_ticking_the_box_adds_the_manager_as_cc(): void
    {
        $manager = $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $this->actingAs($requester = $this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->assertFormFieldIsVisible('notify_manager')
            ->assertSee('AYŞE ŞEF')
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Donanım'], 'title' => 'Test konusu', 'description' => 'Bilgisayar açılmıyor, bakılması lazım.', 'notify_manager' => true])
            ->call('create')
            ->assertActionMounted('confirmCreate')
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $ticket = Ticket::query()->sole();
        $this->assertSame([$manager->id], $ticket->watchers()->pluck('employees.id')->all());
        $this->assertSame($requester->id, $ticket->watchers()->first()->pivot->added_by);
    }

    public function test_box_left_empty_adds_nobody(): void
    {
        $this->person($this->unit, true);
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Donanım'], 'title' => 'Test konusu', 'description' => 'Bilgisayar açılmıyor, bakılması lazım.'])
            ->call('create')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(0, Ticket::query()->sole()->watchers()->count());
    }

    public function test_box_is_hidden_without_a_manager_in_hr(): void
    {
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->assertFormFieldIsHidden('notify_manager');
    }

    public function test_manager_without_company_email_is_named_and_left_out(): void
    {
        $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $this->person($this->unit, true, ['name' => 'ALİ GMAİL', 'email' => 'ali@gmail.com']);
        $this->actingAs($requester = $this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->assertSee(__('ui.notify_manager_unreachable', ['names' => 'ALİ GMAİL']));

        $ticket = app(TicketWorkflowService::class)->open($requester, $this->team, TaskPriorityEnum::Medium, 'Bilgisayar açılmıyor.', ['topic' => 'Donanım'], [], [], true);

        $this->assertSame(['AYŞE ŞEF'], $ticket->watchers()->pluck('name')->all());
    }

    public function test_only_unreachable_managers_hide_the_box(): void
    {
        $this->person($this->unit, true, ['email' => 'ali@gmail.com']);
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->assertFormFieldIsHidden('notify_manager');
    }

    public function test_manager_counts_as_the_required_cc(): void
    {
        $manager = $this->person($this->unit, true);
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Yetki'], 'title' => 'Test konusu', 'description' => 'Muhasebe programına yetki gerekiyor.'])
            ->call('create')
            ->assertHasFormErrors(['watchers' => 'required'])
            ->assertActionNotMounted('confirmCreate')
            ->fillForm(['notify_manager' => true])
            ->call('create')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame([$manager->id], Ticket::query()->sole()->watchers()->pluck('employees.id')->all());
    }

    public function test_manager_already_picked_as_cc_is_added_once(): void
    {
        $manager = $this->person($this->unit, true);
        $requester = $this->account($this->person($this->unit));
        $this->actingAs($requester);

        $ticket = app(TicketWorkflowService::class)->open($requester, $this->team, TaskPriorityEnum::Medium, 'Bilgisayar açılmıyor.', ['topic' => 'Donanım'], [], [$manager->id], true);

        $this->assertSame([$manager->id], $ticket->watchers()->pluck('employees.id')->all());
    }

    // ── Last look ───────────────────────────────────────────────────────

    public function test_request_is_opened_only_after_the_confirmation(): void
    {
        $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'priority' => TaskPriorityEnum::Urgent->value, 'custom_fields' => ['topic' => 'Donanım'], 'title' => 'Test konusu', 'description' => 'Bilgisayar açılmıyor, bakılması lazım.', 'notify_manager' => true])
            ->call('create')
            ->assertActionMounted('confirmCreate')
            ->assertSee(['BT Destek', 'Sistem Destek', TaskPriorityEnum::Urgent->getLabel(), 'AYŞE ŞEF', __('ui.request_confirm_note')]);

        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_summary_says_nobody_is_informed_without_cc(): void
    {
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Donanım'], 'title' => 'Test konusu', 'description' => 'Bilgisayar açılmıyor, bakılması lazım.'])
            ->call('create')
            ->assertSee(__('ui.request_confirm_nobody'));
    }

    public function test_form_errors_are_shown_before_the_confirmation(): void
    {
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Donanım'], 'title' => 'Test konusu', 'description' => 'kısa'])
            ->call('create')
            ->assertHasFormErrors(['description'])
            ->assertActionNotMounted('confirmCreate');

        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_going_back_opens_nothing(): void
    {
        $this->actingAs($this->account($this->person($this->unit)));

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Donanım'], 'title' => 'Test konusu', 'description' => 'Bilgisayar açılmıyor, bakılması lazım.'])
            ->call('create')
            ->call('unmountAction')
            ->assertActionNotMounted('confirmCreate');

        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_requester_adds_the_manager_after_opening(): void
    {
        $manager = $this->person($this->unit, true, ['name' => 'AYŞE ŞEF']);
        $requester = $this->account($this->person($this->unit));
        $this->actingAs($requester);
        $ticket = app(TicketWorkflowService::class)->open($requester, $this->team, TaskPriorityEnum::Medium, 'Bilgisayar açılmıyor.', ['topic' => 'Donanım']);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->mountAction('addWatchers')
            ->assertSee('AYŞE ŞEF')
            ->setActionData(['add_my_manager' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame([$manager->id], $ticket->watchers()->pluck('employees.id')->all());

        $this->app->forgetScopedInstances();
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->mountAction('addWatchers')
            ->assertFormFieldIsHidden('add_my_manager', 'mountedActionForm');
    }
}

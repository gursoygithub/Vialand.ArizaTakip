<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Pages\OrganizationChart;
use App\Filament\Pages\TeamPerformanceReport;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\EmployeeResource\RelationManagers\TeamMembershipsRelationManager;
use App\Filament\Resources\EmployeeResource\RelationManagers\TeamTicketsRelationManager;
use App\Filament\Resources\TeamResource\Pages\ViewTeam;
use App\Filament\Resources\TeamResource\RelationManagers\MembersTodayRelationManager;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketSlaCycle;
use App\Models\User;
use App\Services\DelegationService;
use App\Services\FcmService;
use App\Services\TeamPerformanceService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Personnel list, detail page, its two tables and the performance report
 * say the same about a person, also when HR has several records of them.
 */
class EmployeeScreensAgreeTest extends TestCase
{
    use RefreshDatabase;

    private const EVERYTHING = ['view_any_employee', 'view_employee', 'view_all_employees', 'view_any_team::ticket', 'view_team::ticket', 'view_any_team', 'view_team', 'ticket.view.all', 'page_TeamPerformanceReport'];

    private TicketWorkflowService $workflow;

    private User $requester;

    private User $supervisor;

    private User $ali;

    private Employee $aliOld;

    private Employee $aliNew;

    private User $veli;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00:00'));
        Notification::fake();
        $this->mock(FcmService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull());

        foreach (self::EVERYTHING as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->requester = $this->person('Talep Sahibi');
        $this->supervisor = $this->person('Amir');
        $this->veli = $this->person('Veli Kaya');

        // Ali works on two projects at once: two active HR records.
        $this->ali = $this->person('Ali Yılmaz', '11111111110');
        $this->aliOld = Employee::query()->where('tc_no', '11111111110')->sole();
        $this->aliNew = Employee::factory()->create(['name' => 'Ali Yılmaz', 'email' => 'ali2@example.com', 'tc_no' => '11111111110', 'status' => ActiveStatusEnum::ACTIVE]);

        // 7/24; Urgent = 120 minutes.
        $this->team = Team::factory()->create(['name' => 'Teknik', 'supervisor_employee_id' => $this->supervisor->employee->id]);
        $this->team->members()->attach([$this->aliOld->id, $this->veli->employee->id]);
        $this->workflow = app(TicketWorkflowService::class);
    }

    private function person(string $name, ?string $tc = null): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['name' => $name, 'email' => $email, 'tc_no' => $tc ?? fake()->unique()->numerify('2##########'), 'status' => ActiveStatusEnum::ACTIVE]);

        return User::factory()->create(['name' => $name, 'email' => $email, 'tc_no' => $tc, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);
    }

    private function viewer(array $permissions = self::EVERYTHING): User
    {
        $viewer = $this->person('İzleyen')->givePermissionTo($permissions);
        $this->actingAs($viewer);

        return $viewer;
    }

    private function started(User $by, ?Employee $as = null, string $title = 'Yazıcı'): Ticket
    {
        $ticket = $this->workflow->open($this->requester, $this->team, TaskPriorityEnum::Urgent, 'Çalışmıyor.', [], ['title' => $title]);

        return $this->workflow->startWork($this->workflow->assign($ticket, $as ?? $by->employee, $this->supervisor), $by);
    }

    private function finish(Ticket $ticket, User $by): Ticket
    {
        return $this->workflow->confirm($this->workflow->resolve($ticket->fresh(), $by, 'Tamam.'), $this->requester);
    }

    private function tickets(Employee $owner)
    {
        return Livewire::test(TeamTicketsRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => ViewEmployee::class]);
    }

    public function test_the_list_counts_the_person_not_one_hr_record(): void
    {
        $this->started($this->ali, $this->aliOld);
        $this->viewer();

        foreach ([$this->aliOld, $this->aliNew] as $record) {
            Livewire::test(ListEmployees::class)
                ->assertTableColumnStateSet('held_requests_count', 1, $record)
                ->assertTableColumnFormattedStateSet('team_count', '1 ekip', $record);
            $this->assertSame(1, app(TeamPerformanceService::class)->currentWorkload($record)['active']);
        }

        Livewire::test(ListEmployees::class)
            ->filterTable('team', [$this->team->id])
            ->assertCanSeeTableRecords([$this->aliOld, $this->aliNew]);
        Livewire::test(ViewEmployee::class, ['record' => $this->aliNew->id])->assertSee('Teknik');
    }

    public function test_the_list_and_the_detail_mean_the_same_delay(): void
    {
        $ticket = $this->started($this->ali, $this->aliOld);
        $this->travel(150)->minutes();
        $this->workflow->startWork($this->workflow->assign($ticket, $this->veli->employee, $this->supervisor), $this->veli);
        $this->started($this->ali, $this->aliOld);
        $this->travel(130)->minutes();
        // The team is late on this one, Veli is late as a person as well.
        $fresh = $this->started($this->veli);
        $exempt = $this->started($this->ali, $this->aliNew);
        $this->travel(125)->minutes();
        TicketSlaCycle::query()->where('ticket_id', $exempt->id)->update(['exempted' => true]);
        TicketSlaCycle::query()->where('ticket_id', $fresh->id)->update(['resolution_breached' => true]);
        $fresh->forceFill(['sla_breached' => true])->save();
        $this->viewer();

        $service = app(TeamPerformanceService::class);
        $list = Livewire::test(ListEmployees::class);
        foreach ([$this->aliOld, $this->aliNew, $this->veli->employee, $this->supervisor->employee] as $record) {
            $detail = $service->currentWorkload($record);
            $list->assertTableColumnStateSet('held_requests_count', $detail['active'], $record)
                ->assertTableColumnStateSet('overdue_requests_count', $detail['breached'], $record);
        }
        $this->assertSame(['active' => 2, 'breached' => 1], $service->currentWorkload($this->aliNew), 'the exempted one is no delay');

        $list->sortTable('overdue_requests_count', 'desc')
            ->assertCanSeeTableRecords([$this->veli->employee, $this->aliOld, $this->aliNew, $this->supervisor->employee])
            ->filterTable('overdue')
            ->assertCanSeeTableRecords([$this->veli->employee, $this->aliOld, $this->aliNew])
            ->assertCanNotSeeTableRecords([$this->supervisor->employee]);
        $this->assertSame($this->veli->employee->id, Livewire::test(ListEmployees::class)->sortTable('overdue_requests_count', 'desc')->instance()->getTableRecords()->first()->id);
    }

    public function test_the_requests_table_shows_exactly_the_requests_behind_the_score(): void
    {
        $onTime = $this->finish($this->started($this->ali, $this->aliOld, 'Zamanında biten'), $this->ali);
        $late = $this->started($this->ali, $this->aliNew, 'Geciken iş');
        $this->travel(130)->minutes();
        $handed = $this->workflow->startWork($this->workflow->assign($late, $this->veli->employee, $this->supervisor), $this->veli);
        $exempt = $this->started($this->ali, $this->aliNew, 'Muaf iş');
        $this->travel(130)->minutes();
        $this->finish($exempt, $this->ali);
        TicketSlaCycle::query()->where('ticket_id', $exempt->id)->update(['exempted' => true]);
        $running = $this->started($this->ali, $this->aliNew, 'Süren iş');
        $this->viewer();

        $summary = app(TeamPerformanceService::class)->personReport($this->aliNew)['summary'];
        $this->assertSame([2, 1], [$summary['total'], $summary['personal_breaches']]);

        foreach ([$this->aliOld, $this->aliNew] as $record) {
            $this->tickets($record)
                ->assertCanSeeTableRecords([$onTime, $handed, $exempt, $running])
                ->assertSee('Zamanında biten')
                ->assertTableColumnStateSet('outcome', __('ui.report_on_time'), $onTime)
                ->assertTableColumnStateSet('outcome', __('ui.employee_outcome_late'), $handed)
                ->assertTableColumnStateSet('outcome', __('ui.employee_outcome_exempted'), $exempt)
                ->assertTableColumnStateSet('outcome', null, $running)
                ->assertTableColumnStateSet('involvement', [__('ui.employee_involvement_resolver')], $onTime)
                ->assertTableColumnStateSet('involvement', [__('ui.employee_request_previously')], $handed)
                ->assertTableColumnStateSet('holder', __('ui.employee_request_on_them'), $running)
                ->assertTableColumnStateSet('holder', __('ui.employee_request_this_person'), $onTime)
                ->filterTable('involvement', 'holder')
                ->assertCountTableRecords(app(TeamPerformanceService::class)->currentWorkload($record)['active'])
                ->filterTable('involvement', 'resolver')
                ->assertCountTableRecords(2)
                ->resetTableFilters()
                ->filterTable('outcome', 'late')
                ->assertCountTableRecords($summary['personal_breaches'])
                ->filterTable('outcome', 'on_time')
                ->assertCountTableRecords($summary['on_time']);
        }

        $this->tickets($this->aliNew)->searchTable('Süren')->assertCanSeeTableRecords([$running])->assertCanNotSeeTableRecords([$onTime]);
    }

    public function test_holds_of_deleted_requests_are_gone_everywhere(): void
    {
        $ticket = $this->workflow->hold($this->started($this->ali, $this->aliOld), $this->ali, 'awaiting_parts', 'Parça.');
        $service = app(TeamPerformanceService::class);
        $this->assertSame(1, $service->holdFigures($this->aliNew)['count']);
        $ticket->delete();
        $this->assertSame(0, $service->holdFigures($this->aliNew)['count']);
    }

    public function test_approvers_are_involved_and_supervisors_only_after_the_approval(): void
    {
        $manager = $this->person('Onaylayan');
        $ticket = $this->workflow->open($this->requester, $this->team, TaskPriorityEnum::Urgent, 'Onay bekleyen.');
        $approval = TicketApproval::query()->create(['ticket_id' => $ticket->id, 'level' => 1, 'status' => TicketApproval::PENDING, 'source' => TicketApproval::SOURCE_FALLBACK]);
        $approval->candidates()->create(['employee_id' => $manager->employee->id]);
        $ticket->forceFill(['status' => TaskStatusEnum::PENDING_APPROVAL])->save();
        $this->viewer();

        $this->tickets($manager->employee)
            ->assertCanSeeTableRecords([$ticket])
            ->assertTableColumnStateSet('involvement', [__('ui.employee_involvement_approver')], $ticket);
        $this->tickets($this->supervisor->employee)->assertCanNotSeeTableRecords([$ticket]);
    }

    public function test_teams_say_when_they_are_switched_off_and_what_their_time_runs_on(): void
    {
        $this->team->update(['is_active' => false]);
        $this->viewer();

        $this->assertSame(['Teknik ('.__('ui.employee_team_inactive').')'], EmployeeResource::teamLabels($this->aliNew));
        Livewire::test(TeamMembershipsRelationManager::class, ['ownerRecord' => $this->aliNew, 'pageClass' => ViewEmployee::class])
            ->assertCanSeeTableRecords([$this->team])
            ->assertTableColumnStateSet('is_active', false, $this->team)
            ->assertTableColumnStateSet('clock', __('ui.around_the_clock'), $this->team);
    }

    public function test_the_badge_counts_what_the_list_opens_with(): void
    {
        Employee::factory()->count(3)->create(['status' => ActiveStatusEnum::INACTIVE]);
        $this->viewer();

        $this->assertSame((string) Livewire::test(ListEmployees::class)->instance()->getFilteredTableQuery()->count(), EmployeeResource::getNavigationBadge());
    }

    public function test_the_detail_page_says_who_has_left(): void
    {
        $left = Employee::factory()->create(['name' => 'Giden Kişi', 'status' => ActiveStatusEnum::INACTIVE, 'exit_date' => '2026-11-30', 'email' => '', 'phone' => null]);
        $this->viewer();

        Livewire::test(ViewEmployee::class, ['record' => $left->id])
            ->assertSee('Giden Kişi')
            ->assertSee(__('ui.inactive'))
            ->assertSee('30 Kasım 2026')
            ->assertSee(__('ui.email_status_missing'));
    }

    // ── Rights ──────────────────────────────────────────────────────────

    public function test_without_the_right_to_see_everybody_nothing_leads_to_a_person(): void
    {
        $this->viewer(['view_any_employee', 'view_employee', 'view_any_team', 'view_team', 'view_any_team::ticket']);

        $this->assertFalse(EmployeeResource::canView($this->aliNew));
        $this->get(EmployeeResource::getUrl('view', ['record' => $this->aliNew]))->assertNotFound();
        Livewire::test(ListEmployees::class)->assertCountTableRecords(0)->assertActionHidden('emailIssues');
        Livewire::test(MembersTodayRelationManager::class, ['ownerRecord' => $this->team, 'pageClass' => ViewTeam::class])
            ->assertCanSeeTableRecords([$this->aliOld])
            ->assertSee(__('ui.team_members_today_hint'))
            ->assertDontSeeHtml(EmployeeResource::getUrl('view', ['record' => $this->aliOld]));
    }

    public function test_the_requests_table_tells_when_it_shows_only_a_part(): void
    {
        $this->started($this->ali, $this->aliOld);
        $this->viewer();
        $this->tickets($this->aliNew)->assertDontSee(__('ui.employee_requests_partial'));

        $this->viewer(array_diff(self::EVERYTHING, ['ticket.view.all']));
        $this->tickets($this->aliNew)->assertCountTableRecords(0)->assertSee(__('ui.employee_requests_partial'));
    }

    public function test_the_organisation_chart_links_only_people_that_open(): void
    {
        Permission::findOrCreate('page_OrganizationChart', 'web');
        $viewer = $this->viewer([...self::EVERYTHING, 'page_OrganizationChart']);
        $link = EmployeeResource::getUrl('view', ['record' => $this->aliNew]);
        Livewire::test(OrganizationChart::class)->call('selectPerson', $this->aliNew->id)->assertSeeHtml($link);

        $viewer->syncPermissions(['page_OrganizationChart']);
        $this->actingAs($viewer->fresh());
        Livewire::test(OrganizationChart::class)->call('selectPerson', $this->aliNew->id)->assertOk()->assertSee('Ali Yılmaz')->assertDontSeeHtml($link);
    }

    /**
     * The report and the person's page are two views of the same rows.
     */
    public function test_the_report_and_the_personnel_page_agree(): void
    {
        $this->finish($this->started($this->ali, $this->aliOld), $this->ali);
        $late = $this->started($this->ali, $this->aliNew);
        $this->travel(150)->minutes();
        $this->finish($this->workflow->startWork($this->workflow->assign($late, $this->veli->employee, $this->supervisor), $this->veli), $this->veli);
        $viewer = $this->viewer();

        $service = app(TeamPerformanceService::class);
        $people = collect($service->report(now()->startOfMonth(), now()->endOfDay(), $viewer)['people'])->keyBy('name');

        foreach ([$this->aliNew, $this->veli->employee] as $employee) {
            $own = $service->personReport($employee)['summary'];
            $this->assertSame($own, array_intersect_key($people[$employee->name], $own), $employee->name);
        }
        $this->assertSame([2, 1], [$people['Ali Yılmaz']['total'], $people['Ali Yılmaz']['personal_breaches']]);
    }

    /**
     * Opening a person needs the personnel right, the figures need the report.
     */
    public function test_the_personnel_right_alone_shows_no_performance(): void
    {
        $this->started($this->ali, $this->aliOld);
        $this->travel(150)->minutes();
        $this->viewer(['view_any_employee', 'view_employee', 'view_all_employees', 'view_any_team::ticket', 'view_team::ticket', 'ticket.view.all']);

        Livewire::test(ViewEmployee::class, ['record' => $this->aliNew->id])
            ->assertOk()
            ->assertSee('Teknik')
            ->assertDontSee(__('ui.employee_sla_analysis'))
            ->assertDontSee(__('ui.employee_team_breakdown'));
        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$this->aliNew])
            ->assertTableColumnHidden('held_requests_count')
            ->assertTableColumnHidden('overdue_requests_count');
        $this->tickets($this->aliNew)->assertCountTableRecords(1)->assertTableColumnHidden('outcome');
    }

    public function test_a_supervisor_opens_their_people_and_sees_only_their_teams_figures(): void
    {
        // Ali also works in somebody else's team, late there.
        $otherSupervisor = $this->person('Başka Amir');
        $otherTeam = Team::factory()->create(['name' => 'Elektrik', 'supervisor_employee_id' => $otherSupervisor->employee->id]);
        $otherTeam->members()->attach($this->aliNew->id);
        $stranger = $this->person('Yabancı')->employee;
        $otherTeam->members()->attach($stranger->id);

        $this->finish($this->started($this->ali, $this->aliOld), $this->ali);
        $there = $this->workflow->open($this->requester, $otherTeam, TaskPriorityEnum::Urgent, 'Kablo.');
        $this->workflow->startWork($this->workflow->assign($there, $this->aliNew, $otherSupervisor), $this->ali);
        $this->travel(150)->minutes();

        // No personnel permission at all: the "Ekip Amiri" role is enough.
        $this->supervisor->givePermissionTo('page_TeamPerformanceReport', 'view_any_team::ticket', 'view_team::ticket');
        $this->actingAs($this->supervisor);

        $this->get(EmployeeResource::getUrl('index'))->assertOk();
        $this->get(EmployeeResource::getUrl('view', ['record' => $this->aliNew]))->assertOk()
            ->assertSee(__('ui.employee_scope_teams'))
            ->assertSee('%100,0')
            ->assertDontSee('%50,0');
        $this->get(EmployeeResource::getUrl('view', ['record' => $stranger]))->assertNotFound();

        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$this->aliOld, $this->aliNew, $this->veli->employee, $this->supervisor->employee])
            ->assertCanNotSeeTableRecords([$stranger, $otherSupervisor->employee, $this->requester->employee])
            ->assertTableColumnStateSet('overdue_requests_count', 0, $this->aliNew)
            ->assertActionHidden('emailIssues');

        // The same person, the same figures as in this supervisor's report.
        $service = app(TeamPerformanceService::class);
        $own = $service->personReport($this->aliNew, $service->reportTeamIds($this->supervisor))['summary'];
        $inReport = collect($service->report(now()->startOfMonth(), now()->endOfDay(), $this->supervisor)['people'])->firstWhere('name', 'Ali Yılmaz');
        $this->assertSame($own, array_intersect_key($inReport, $own));
        $this->assertSame([1, 0], [$own['total'], $own['personal_breaches']]);
        $this->assertSame([2, 1], array_values(array_intersect_key($service->personReport($this->aliNew)['summary'], ['total' => 1, 'personal_breaches' => 1])));
    }

    public function test_supervising_does_not_widen_the_right_to_see_everybody(): void
    {
        // "Tüm personeli görme" without the personnel screen itself.
        $this->supervisor->givePermissionTo('view_all_employees');
        $this->actingAs($this->supervisor);

        $this->assertFalse(EmployeeResource::seesEverybody());
        $this->assertFalse(EmployeeResource::canView($this->requester->employee));
        Livewire::test(ListEmployees::class)->assertCanNotSeeTableRecords([$this->requester->employee]);
    }

    public function test_a_report_delegate_sees_the_figures_but_opens_nobody(): void
    {
        Permission::findOrCreate(DelegationService::PERMISSION_GRANT, 'web');
        $this->supervisor->givePermissionTo(DelegationService::PERMISSION_GRANT);
        $delegate = $this->person('Rapor Vekili');
        app(DelegationService::class)->grant($this->supervisor, ['delegate_employee_id' => $delegate->employee->id, 'rights' => [DelegationService::VIEW_REPORT], 'team_ids' => [$this->team->id]]);
        $this->finish($this->started($this->ali, $this->aliOld), $this->ali);
        $this->travel(1)->minute();
        $this->actingAs($delegate);

        Livewire::test(TeamPerformanceReport::class)->assertSee('Ali Yılmaz')
            ->assertDontSeeHtml(EmployeeResource::getUrl('view', ['record' => $this->aliOld]));
        $this->assertFalse(EmployeeResource::canViewAny());
        $this->assertFalse(EmployeeResource::canView($this->aliOld));
    }
}

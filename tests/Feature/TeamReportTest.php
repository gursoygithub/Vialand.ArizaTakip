<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\UserStatusEnum;
use App\Exports\TeamPerformanceExport;
use App\Filament\Pages\TeamPerformanceReport;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Widgets\RequestOverviewStats;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketSlaCycle;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Services\DelegationService;
use App\Services\FcmService;
use App\Services\TeamPerformanceService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as Writer;
use Maatwebsite\Excel\Facades\Excel;
use Mockery\MockInterface;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The report page as a whole: its numbers agree with each other and with
 * the dashboard, stay what they were, and show nobody more than their
 * rights. The rules of the score itself: PersonalPerformanceTest.
 */
class TeamReportTest extends TestCase
{
    use RefreshDatabase;

    private TicketWorkflowService $workflow;

    private User $requester;

    private User $supervisor;

    private User $ali;

    private User $veli;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00:00'));
        Notification::fake();
        $this->mock(FcmService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull());

        foreach (['page_TeamPerformanceReport', 'ticket.export', 'view_any_team::ticket', 'view_team::ticket', 'widget_RequestOverviewStats', DelegationService::PERMISSION_GRANT] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->requester = $this->person('Talep Sahibi');
        $this->supervisor = $this->person('Amir');
        $this->ali = $this->person('Ali Yılmaz');
        $this->veli = $this->person('Veli Kaya');
        $this->supervisor->givePermissionTo('page_TeamPerformanceReport', 'view_any_team::ticket', 'view_team::ticket', DelegationService::PERMISSION_GRANT);

        $this->team = $this->teamOf($this->supervisor);
        $this->workflow = app(TicketWorkflowService::class);
    }

    private function person(string $name): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE]);

        return User::factory()->create(['name' => $name, 'email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);
    }

    private function teamOf(User $supervisor): Team
    {
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisor->employee->id]);
        $team->members()->attach([$this->ali->employee->id, $this->veli->employee->id]);

        return $team;
    }

    /**
     * Urgent on a 7/24 team: 120 minutes.
     */
    private function started(User $by, string $title = 'Yazıcı', ?Team $team = null, ?User $supervisor = null): Ticket
    {
        $ticket = $this->workflow->open($this->requester, $team ?? $this->team, TaskPriorityEnum::Urgent, 'Çalışmıyor.', [], ['title' => $title]);

        return $this->workflow->startWork($this->workflow->assign($ticket, $by->employee, $supervisor ?? $this->supervisor), $by);
    }

    private function finish(Ticket $ticket, User $by): Ticket
    {
        return $this->workflow->confirm($this->workflow->resolve($ticket->fresh(), $by, 'Tamam.'), $this->requester);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(?User $viewer = null, array $filters = []): array
    {
        $this->app->forgetScopedInstances();

        return app(TeamPerformanceService::class)->report(now()->startOfMonth(), now()->endOfDay(), $viewer ?? $this->supervisor, $filters);
    }

    private function wait(int $minutes): void
    {
        $this->travel($minutes)->minutes();
    }

    // ── The numbers ─────────────────────────────────────────────────────

    public function test_open_late_requests_count_when_the_period_ends_a_moment_ago(): void
    {
        $this->started($this->ali);
        $this->wait(300);

        // The dashboard passes now(), which is past by the time it is used.
        $until = now();
        $this->travel(5)->milliseconds();
        $figures = app(TeamPerformanceService::class)->figuresFor(Ticket::query(), now()->startOfMonth(), $until);

        $this->assertSame([1, 1], [$figures['total'], $figures['breached']]);
    }

    public function test_the_dashboard_does_not_call_an_exempted_delay_late(): void
    {
        $this->supervisor->givePermissionTo('widget_RequestOverviewStats');
        $this->actingAs($this->supervisor);
        $this->started($this->ali);
        $this->wait(300);
        $late = fn (): string => (string) collect((fn () => $this->getStats())->call(new RequestOverviewStats))->get(2)->getValue();

        $this->assertSame('1', $late());
        TicketSlaCycle::query()->update(['exempted' => true, 'resolution_breached' => true]);
        $this->assertSame('0', $late());
    }

    public function test_a_request_is_one_request_of_a_company_however_many_worked_on_it(): void
    {
        Employee::query()->update(['company_id' => Company::factory()->create(['name' => 'Tek Şirket'])->id]);
        $ticket = $this->started($this->ali);
        $this->wait(200);
        $ticket = $this->workflow->startWork($this->workflow->assign($ticket, $this->veli->employee, $this->supervisor), $this->veli);
        $this->finish($ticket, $this->veli);

        $company = $this->report()['companies'][0];

        $this->assertSame([2, 1, 1, 0.0], [$company['people'], $company['total'], $company['personal_breaches'], $company['compliance']]);
    }

    public function test_a_past_average_does_not_follow_later_shift_changes(): void
    {
        $ticket = $this->started($this->ali);
        $this->wait(90);
        $this->finish($ticket, $this->ali);
        $this->assertSame(90, $this->report()['summary']['avg_resolution_minutes']);

        // Another calendar afterwards, on which that hour and a half was no work.
        $nights = WorkCalendar::factory()->create(['is_24_7' => false, 'working_hours' => ['mon' => ['start' => '22:00', 'end' => '23:00']]]);
        TicketSlaCycle::query()->update(['work_calendar_id' => $nights->id]);

        $this->assertSame(90, $this->report()['summary']['avg_resolution_minutes']);
    }

    public function test_a_refused_resolution_is_measured_again(): void
    {
        $ticket = $this->started($this->ali);
        $this->wait(30);
        $ticket = $this->workflow->resolve($ticket, $this->ali, 'Tamam.');
        $this->wait(500);
        $ticket = $this->workflow->rejectResolution($ticket, $this->requester, 'Olmamış.');
        $this->assertNull($ticket->currentCycle->worked_minutes);
        $this->wait(20);
        $this->finish($ticket, $this->ali);

        $this->assertSame(50, $this->report()['summary']['avg_resolution_minutes'], 'without the wait for the requester');
    }

    public function test_every_breakdown_adds_up_to_the_summary(): void
    {
        $this->finish($this->started($this->ali), $this->ali);
        $handed = $this->started($this->ali);
        $this->wait(100);
        $this->workflow->startWork($this->workflow->assign($handed, $this->veli->employee, $this->supervisor), $this->veli);
        $this->started($this->veli);
        $this->wait(125);
        $this->workflow->reject($this->workflow->open($this->requester, $this->team, TaskPriorityEnum::Low, 'Mükerrer.'), $this->supervisor, \App\Enums\RejectionReasonEnum::cases()[0], 'Aynısı var.');

        $report = $this->report();
        $s = $report['summary'];

        $this->assertSame(3, $s['total']);
        $this->assertSame($s['breached'], $s['personal_breaches'] + $s['handover_breaches'] + $s['dispatch_delays']);
        $this->assertCount($s['breached'], $report['late'], 'the list shows exactly the late ones');
        $this->assertSame($s['breached'], $s['open_late']);

        foreach (['teams', 'types', 'priorities', 'categories'] as $table) {
            $this->assertSame($s['total'], collect($report[$table])->sum('total'), $table);
            $this->assertSame($s['breached'], collect($report[$table])->sum('breached'), $table);
        }
    }

    public function test_holds_are_in_the_report_as_the_hold_window_promises(): void
    {
        $ticket = $this->workflow->hold($this->started($this->ali), $this->ali, 'awaiting_parts', 'Parça bekleniyor.');
        $this->wait(45);
        $this->finish($this->workflow->resume($ticket, $this->ali), $this->ali);

        $report = $this->report();

        $this->assertSame([1, 45], [$report['summary']['holds'], $report['summary']['hold_minutes']]);
        $this->assertSame([1, 45], [$report['teams'][0]['holds'], $report['teams'][0]['hold_minutes']]);
        $this->assertSame([1, 45], [$report['people'][0]['holds'], $report['people'][0]['hold_minutes']]);
        $this->assertSame(1, array_sum($report['hold_reasons']));
    }

    public function test_the_trend_gives_each_month_its_own_requests(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 08:00:00'));
        $this->finish($this->started($this->ali), $this->ali);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00:00'));
        $this->started($this->ali);
        $this->wait(300);

        $trend = app(TeamPerformanceService::class)->trend(now()->endOfDay(), $this->supervisor);

        $this->assertCount(6, $trend);
        $this->assertSame(['2026-11', 1, 100.0, false], [$trend[4]['month']->format('Y-m'), $trend[4]['total'], $trend[4]['compliance'], $trend[4]['running']]);
        $this->assertSame(['2026-12', 1, 0.0, true], [$trend[5]['month']->format('Y-m'), $trend[5]['total'], $trend[5]['compliance'], $trend[5]['running']]);
        $this->assertSame(array_fill(0, 4, 0), array_column(array_slice($trend, 0, 4), 'total'));
        $this->assertSame($this->report()['summary']['total'], $trend[5]['total'], 'this month is the same on both');
    }

    // ── Who sees what ───────────────────────────────────────────────────

    public function test_a_report_delegate_sees_the_numbers_but_not_the_requests(): void
    {
        $delegate = $this->person('Rapor Vekili');
        app(DelegationService::class)->grant($this->supervisor, [
            'delegate_employee_id' => $delegate->employee->id, 'rights' => [DelegationService::VIEW_REPORT], 'team_ids' => [$this->team->id],
        ]);
        $other = $this->person('Başka Amir');
        $otherTeam = $this->teamOf($other);
        $this->started($this->ali, 'Gizli konu');
        $this->started($this->ali, 'Başka ekibin işi', $otherTeam, $other);
        $this->wait(300);

        $report = $this->report($delegate);
        $this->assertSame(1, $report['summary']['total']);
        $this->assertNull($report['late'][0]['title']);
        $this->assertNull($report['late'][0]['url']);
        $this->assertSame(0, $this->report($delegate, ['team_ids' => [$otherTeam->id]])['summary']['total'], 'a team asked for by its id');

        $this->actingAs($delegate);
        Livewire::test(TeamPerformanceReport::class)
            ->assertOk()
            ->assertSee(__('ui.report_late_hidden'))
            ->assertDontSee('Gizli konu')
            ->assertDontSee($otherTeam->name)
            ->assertActionHidden('downloadExcel')
            ->assertActionHidden('downloadPdf')
            ->call('onlyTeam', $otherTeam->id)
            ->assertDontSee('Başka ekibin işi');

        // The supervisor opens them from the list.
        $this->assertSame('Gizli konu', $this->report()['late'][0]['title']);
        $this->assertStringContainsString('#talep-sla', $this->report()['late'][0]['url']);
    }

    // ── The page and its files ──────────────────────────────────────────

    public function test_periods_are_one_click_and_dates_may_be_the_wrong_way_round(): void
    {
        $this->started($this->ali);
        $this->wait(300);
        $this->actingAs($this->supervisor);

        $page = Livewire::test(TeamPerformanceReport::class)
            ->assertSee('%0,0')
            ->call('usePeriod', 'last_month')
            ->assertSet('filters.from', '2026-11-01')
            ->assertSet('filters.to', '2026-11-30')
            ->assertSee(__('ui.report_empty'))
            ->call('usePeriod', 'nonsense')
            ->assertSet('filters.from', '2026-11-01')
            ->set('filters.from', '2026-12-31')
            ->set('filters.to', '2026-12-01');

        $this->assertSame(1, $page->instance()->report()['summary']['total']);
    }

    public function test_the_files_hold_what_the_screen_shows(): void
    {
        $this->started($this->ali, '=HYPERLINK("http://kotu.example")');
        $this->wait(300);
        $this->supervisor->givePermissionTo('ticket.export');
        $this->actingAs($this->supervisor);

        Livewire::test(TeamPerformanceReport::class)
            ->callAction('downloadExcel')->assertFileDownloaded('ekip-performans-2026-12-01_2026-12-14.xlsx');
        Livewire::test(TeamPerformanceReport::class)
            ->callAction('downloadPdf')->assertFileDownloaded('ekip-performans-2026-12-01_2026-12-14.pdf');

        $path = tempnam(sys_get_temp_dir(), 'rapor');
        file_put_contents($path, Excel::raw(new TeamPerformanceExport($this->report(), ['Dönem' => 'Aralık']), Writer::XLSX));
        $book = IOFactory::load($path);
        unlink($path);

        $this->assertSame([__('ui.report_overview'), __('ui.teams'), __('ui.report_people'), __('ui.report_late_list'), __('ui.report_split')], $book->getSheetNames());
        $late = $book->getSheetByName(__('ui.report_late_list'));
        $this->assertSame(DataType::TYPE_STRING, $late->getCell('B2')->getDataType(), 'a subject never runs as a formula');
        $this->assertSame('3 sa', $late->getCell('F2')->getValue());
        $this->assertSame('Ali Yılmaz', $late->getCell('G2')->getValue());
        $this->assertSame(1, (int) $book->getSheetByName(__('ui.teams'))->getCell('E2')->getValue());
    }

    public function test_working_hours_are_never_called_days(): void
    {
        $office = WorkCalendar::factory()->create(['is_24_7' => false]);

        $this->assertSame('24 '.__('ui.hours_short'), TeamTicketResource::targetDuration(1440, $office));
        $this->assertSame('1 '.__('ui.days'), TeamTicketResource::targetDuration(1440, null));
    }
}

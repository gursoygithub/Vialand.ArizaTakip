<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\BreachAttributionEnum;
use App\Enums\ExemptionReasonEnum;
use App\Enums\HoldReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Pages\ManageGeneralSettings;
use App\Filament\Pages\TeamPerformanceReport;
use App\Filament\Widgets\RequestOverviewStats;
use App\Http\Resources\TicketDetailResource;
use App\Jobs\ProcessTeamTicketSla;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketSlaCycle;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Services\FcmService;
use App\Services\SlaExemptionService;
use App\Services\TeamPerformanceService;
use App\Services\TicketWorkflowService;
use App\Settings\GeneralSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Nobody is charged for time that was not theirs, and nobody looks better
 * than they are (docs/performans-hesaplama.html). Urgent on a 7/24 team:
 * 120 minutes.
 */
class PersonalPerformanceTest extends TestCase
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

        $this->requester = $this->person('Talep Sahibi');
        $this->supervisor = $this->person('Amir');
        $this->ali = $this->person('Ali');
        $this->veli = $this->person('Veli');

        $this->team = Team::factory()->create(['supervisor_employee_id' => $this->supervisor->employee->id]);
        $this->team->members()->attach([$this->ali->employee->id, $this->veli->employee->id]);
        $this->workflow = app(TicketWorkflowService::class);
    }

    private function person(string $name): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE]);

        return User::factory()->create(['name' => $name, 'email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);
    }

    private function open(): Ticket
    {
        return $this->workflow->open($this->requester, $this->team, TaskPriorityEnum::Urgent, 'Arıza.');
    }

    private function give(Ticket $ticket, User $to): Ticket
    {
        return $this->workflow->assign($ticket->fresh(), $to->employee, $this->supervisor);
    }

    private function resolve(Ticket $ticket, User $by): Ticket
    {
        $ticket = $ticket->fresh();

        if ($ticket->status->name === 'ASSIGNED') {
            $ticket = $this->workflow->startWork($ticket, $by);
        }

        return $this->workflow->resolve($ticket, $by, 'Tamam.');
    }

    private function finish(Ticket $ticket, User $by): Ticket
    {
        return $this->workflow->confirm($this->resolve($ticket, $by), $this->requester);
    }

    private function wait(int $minutes): void
    {
        $this->travel($minutes)->minutes();
    }

    private function sweep(): void
    {
        app()->call([new ProcessTeamTicketSla, 'handle']);
    }

    /**
     * Requests counted and requests late, as "total/late".
     */
    private function score(User $user): string
    {
        $figures = app(TeamPerformanceService::class)->personReport($user->employee)['summary'];

        return $figures['total'].'/'.$figures['personal_breaches'];
    }

    /**
     * @return array<string, mixed>
     */
    private function teamFigures(): array
    {
        return app(TeamPerformanceService::class)->report(now()->subMonth(), now()->endOfDay(), $this->supervisor)['summary'];
    }

    private function cycle(Ticket $ticket): TicketSlaCycle
    {
        return $ticket->currentCycle()->first();
    }

    // ── The person's own time ───────────────────────────────────────────

    public function test_time_the_supervisor_waited_is_not_charged_to_the_person(): void
    {
        $ticket = $this->open();
        $this->wait(88);
        $ticket = $this->give($ticket, $this->ali);
        $this->wait(40);
        $this->finish($ticket, $this->ali);

        $this->assertSame('1/0', $this->score($this->ali));
        $this->assertSame(1, $this->teamFigures()['dispatch_delays'], 'the team still is late');
    }

    public function test_the_whole_target_belongs_to_the_person_and_not_a_minute_more(): void
    {
        $ticket = $this->open();
        $this->wait(300);
        $ticket = $this->give($ticket, $this->ali);
        $this->wait(120);
        $this->finish($ticket, $this->ali);
        $this->assertSame('1/0', $this->score($this->ali));

        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(121);
        $this->finish($ticket, $this->ali);
        $this->assertSame('2/1', $this->score($this->ali));
    }

    public function test_giving_it_away_and_taking_it_back_adds_up(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(100);
        $ticket = $this->give($ticket, $this->veli);
        $ticket = $this->give($ticket, $this->ali);
        $this->wait(60);
        $this->finish($ticket, $this->ali);

        $this->assertSame('1/1', $this->score($this->ali));
        $this->assertSame('0/0', $this->score($this->veli));
    }

    public function test_a_handover_in_time_charges_nobody_but_the_team(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(90);
        $ticket = $this->give($ticket, $this->veli);
        $this->wait(90);
        $this->finish($ticket, $this->veli);

        $this->assertSame('0/0', $this->score($this->ali));
        $this->assertSame('1/0', $this->score($this->veli));
        $this->assertSame(1, $this->teamFigures()['handover_breaches']);
    }

    public function test_handing_over_late_does_not_pass_the_delay_on(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(200);
        $ticket = $this->give($ticket, $this->veli);
        $this->wait(10);
        $this->finish($ticket, $this->veli);

        $this->assertSame('1/1', $this->score($this->ali));
        $this->assertSame('1/0', $this->score($this->veli));
    }

    public function test_holds_do_not_use_up_the_persons_time(): void
    {
        $ticket = $this->workflow->startWork($this->give($this->open(), $this->ali), $this->ali);
        $this->wait(60);
        $ticket = $this->workflow->hold($ticket, $this->ali, HoldReasonEnum::AwaitingParts, 'Kompresör bekleniyor.');
        $this->wait(600);
        $ticket = $this->workflow->resume($ticket, $this->ali);
        $this->wait(50);
        $this->finish($ticket, $this->ali);

        $this->assertSame('1/0', $this->score($this->ali));
        $this->assertSame(110, $ticket->assignments()->first()->used_minutes);
    }

    public function test_only_working_hours_use_up_the_persons_time(): void
    {
        $days = array_fill_keys(['1', '2', '3', '4', '5'], ['start' => '08:30', 'end' => '18:00']);
        $this->team->update(['work_calendar_id' => WorkCalendar::factory()->create(['is_24_7' => false, 'working_hours' => $days])->id]);
        $this->team->refresh();

        $this->travelTo(CarbonImmutable::parse('2026-12-18 17:00:00')); // Friday
        $ticket = $this->give($this->open(), $this->ali);
        $this->travelTo(CarbonImmutable::parse('2026-12-21 09:00:00')); // Monday
        $this->finish($ticket, $this->ali);

        $this->assertSame('1/0', $this->score($this->ali));
        $this->assertSame(90, $ticket->assignments()->first()->used_minutes);
    }

    public function test_the_owner_of_a_delay_becomes_the_person_only_when_their_time_is_up(): void
    {
        $ticket = $this->open();
        $this->wait(60);
        $ticket = $this->give($ticket, $this->ali);

        $this->wait(70);
        $this->sweep();
        $this->assertSame(BreachAttributionEnum::Dispatch, $this->cycle($ticket)->breach_attribution);
        $this->assertFalse(app(SlaExemptionService::class)->canRequest($this->cycle($ticket), $this->ali));

        $this->wait(60);
        $this->sweep();
        $this->assertSame(BreachAttributionEnum::Person, $this->cycle($ticket)->breach_attribution);
        $this->assertSame($this->ali->employee->id, $this->cycle($ticket)->breach_employee_id);
        $this->assertTrue(app(SlaExemptionService::class)->canRequest($this->cycle($ticket), $this->ali));
    }

    // ── "Çözülmedi" ─────────────────────────────────────────────────────

    public function test_after_a_refused_resolution_there_is_time_to_finish(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(115);
        $ticket = $this->resolve($ticket, $this->ali);
        $this->travel(2)->days();
        $ticket = $this->workflow->rejectResolution($ticket, $this->requester, 'Hâlâ akıtıyor.');

        $this->assertSame(25, $this->cycle($ticket)->grace_minutes); // 30 of 120, 5 were left
        $this->wait(30);
        $this->finish($ticket, $this->ali);
        $this->assertSame('1/0', $this->score($this->ali));
        $this->assertSame(0, $this->teamFigures()['breached']);
    }

    public function test_the_extra_time_is_not_endless(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(115);
        $ticket = $this->workflow->rejectResolution($this->resolve($ticket, $this->ali), $this->requester, 'Olmadı.');
        $this->wait(31);
        $this->finish($ticket, $this->ali);

        $this->assertSame('1/1', $this->score($this->ali));
    }

    public function test_no_extra_time_when_enough_is_left_or_it_was_already_late(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(20);
        $ticket = $this->workflow->rejectResolution($this->resolve($ticket, $this->ali), $this->requester, 'Olmadı.');
        $this->assertSame(0, $this->cycle($ticket)->grace_minutes);

        $ticket = $this->give($this->open(), $this->veli);
        $this->wait(150);
        $ticket = $this->workflow->rejectResolution($this->resolve($ticket, $this->veli), $this->requester, 'Olmadı.');
        $this->assertSame(0, $this->cycle($ticket)->grace_minutes);
        $this->finish($ticket, $this->veli);
        $this->assertSame('1/1', $this->score($this->veli));
    }

    public function test_a_person_given_the_request_late_also_gets_time_after_a_refusal(): void
    {
        $ticket = $this->open();
        $this->wait(200);
        $ticket = $this->give($ticket, $this->ali);
        $this->wait(118);
        $ticket = $this->workflow->rejectResolution($this->resolve($ticket, $this->ali), $this->requester, 'Olmadı.');
        $this->wait(29);
        $this->finish($ticket, $this->ali);

        $this->assertSame('1/0', $this->score($this->ali));
    }

    public function test_the_extra_time_comes_from_the_settings_screen(): void
    {
        $this->supervisor->givePermissionTo(Permission::findOrCreate('page_ManageGeneralSettings', 'web'));
        $this->actingAs($this->supervisor);

        Livewire::test(ManageGeneralSettings::class)
            ->assertFormFieldExists('resolution_grace_percent')
            ->assertFormFieldDoesNotExist('sla_threshold')
            ->fillForm(['resolution_grace_percent' => 50, 'mail_allowed_domains' => ['example.com']])
            ->call('save')
            ->assertHasNoFormErrors();

        app(GeneralSettings::class)->refresh();
        $this->workflow = app(TicketWorkflowService::class);
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(115);
        $ticket = $this->workflow->rejectResolution($this->resolve($ticket, $this->ali), $this->requester, 'Olmadı.');
        $this->assertSame(55, $this->cycle($ticket)->grace_minutes);
    }

    // ── Nobody looks better than they are ───────────────────────────────

    public function test_an_open_late_request_counts_at_once(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(119);
        $this->assertSame('0/0', $this->score($this->ali));

        $this->wait(2);
        $this->assertSame('1/1', $this->score($this->ali), 'even before the sweep flags it');
        $this->assertSame(1, $this->teamFigures()['breached']);
        $this->assertSame(1, app(TeamPerformanceService::class)->currentWorkload($this->ali->employee)['breached']);

        $this->finish($ticket, $this->ali);
        $this->assertSame('1/1', $this->score($this->ali), 'and not twice');
    }

    public function test_an_open_late_request_is_not_in_a_past_period(): void
    {
        $this->give($this->open(), $this->ali);
        $this->travel(40)->days();

        $past = app(TeamPerformanceService::class)->report(now()->subDays(50), now()->subDays(10), $this->supervisor);
        $this->assertSame(0, $past['summary']['total']);
    }

    public function test_a_resolved_request_counts_before_it_is_confirmed(): void
    {
        $this->resolve($this->give($this->open(), $this->ali), $this->ali);

        $this->assertSame('1/0', $this->score($this->ali));
    }

    public function test_a_reopened_request_counts_once(): void
    {
        $ticket = $this->finish($this->give($this->open(), $this->ali), $this->ali);
        $ticket = $this->workflow->reopen($ticket, $this->requester, 'Tekrarladı.');
        $ticket = $this->finish($ticket, $this->ali);
        $this->assertSame('1/0', $this->score($this->ali));

        $this->workflow->reopen($ticket, $this->requester, 'Yine.');
        $this->wait(130);
        $this->assertSame('1/1', $this->score($this->ali), 'late once is late');
        $this->assertSame(1, $this->teamFigures()['total']);
    }

    public function test_cancelling_a_late_request_does_not_undo_the_delay(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(130);
        $this->workflow->cancel($ticket, $this->supervisor, 'Gerek kalmadı.');

        $this->assertSame('1/1', $this->score($this->ali));
        $this->assertSame(1, $this->teamFigures()['cancelled_after_breach']);
    }

    public function test_cancelled_in_time_rejected_transferred_and_exempted_never_count(): void
    {
        $this->workflow->cancel($this->give($this->open(), $this->ali), $this->supervisor, 'Vazgeçildi.');

        $late = $this->give($this->open(), $this->ali);
        $moved = $this->give($this->open(), $this->ali);
        $this->workflow->transfer($moved, Team::factory()->create(), $this->supervisor, 'Yanlış ekip.');
        $excused = $this->give($this->open(), $this->ali);
        $this->wait(130);
        $this->workflow->reject($late, $this->supervisor, RejectionReasonEnum::Duplicate);
        $this->workflow->flagResolutionBreach($this->cycle($excused));

        $approver = $this->person('Onaycı');
        $approver->givePermissionTo(Permission::findOrCreate(SlaExemptionService::PERMISSION_APPROVE, 'web'));
        $service = app(SlaExemptionService::class);
        $service->approve($service->request($this->cycle($excused), $this->ali, ExemptionReasonEnum::OffDuty, 'İzindeydim.'), $approver);

        $this->assertSame('0/0', $this->score($this->ali));
        $this->assertSame(0, $this->teamFigures()['total']);
        $this->assertSame('İzinli / vardiya dışı', ExemptionReasonEnum::OffDuty->getLabel());
    }

    // ── What people see ─────────────────────────────────────────────────

    public function test_quality_figures_stay_out_of_the_score(): void
    {
        $ticket = $this->resolve($this->give($this->open(), $this->ali), $this->ali);
        $this->workflow->confirm($ticket, $this->requester, 1, 'Kötüydü.');
        $figures = app(TeamPerformanceService::class)->personReport($this->ali->employee)['summary'];

        $this->assertSame(100.0, $figures['compliance']);
        $this->assertSame(1.0, $figures['satisfaction']);
    }

    public function test_few_requests_get_no_colour(): void
    {
        $this->assertSame('gray', TeamPerformanceService::tone(0.0, 80.0, 4));
        $this->assertSame('danger', TeamPerformanceService::tone(0.0, 80.0, 5));
        $this->assertSame('warning', TeamPerformanceService::tone(60.0, 80.0, 5));
        $this->assertSame('success', TeamPerformanceService::tone(80.0, 80.0, 5));
        $this->assertSame('gray', TeamPerformanceService::tone(null, null, 0));
    }

    public function test_the_app_shows_the_holder_their_own_time(): void
    {
        $ticket = $this->open();
        $this->wait(100);
        $ticket = $this->give($ticket, $this->ali);
        $this->wait(30);

        $view = function (User $user) use ($ticket): ?array {
            $request = Request::create('/');
            $request->setUserResolver(fn (): User => $user);

            return (new TicketDetailResource($ticket->fresh()))->toArray($request)['assignee_sla'];
        };

        $this->assertSame(['label' => '1 sa 30 dk kaldı', 'tone' => 'success', 'remaining_minutes' => 90, 'late' => false], $view($this->ali));
        $this->assertNotNull($view($this->supervisor));
        $this->assertNull($view($this->requester));
    }

    public function test_the_request_page_and_employee_page_open_with_late_people(): void
    {
        $ticket = $this->give($this->open(), $this->ali);
        $this->wait(130);
        $this->sweep();

        foreach (['view_any_team::ticket', 'view_team::ticket', 'view_any_employee', 'view_employee', 'view_all_employees', 'page_TeamPerformanceReport', 'widget_RequestOverviewStats'] as $name) {
            $this->supervisor->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        $this->actingAs($this->supervisor);
        $this->get($ticket->panelUrl())->assertOk()->assertSee(__('ui.sla_personal'));
        $this->get(route('filament.dashboard.resources.employees.view', $this->ali->employee))->assertOk()->assertSee(__('ui.report_performance'));
        $this->get(TeamPerformanceReport::getUrl())->assertOk()->assertSee('Ali');
        Livewire::test(RequestOverviewStats::class)->assertOk();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Exceptions\InvalidPersonnelMessageException;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\EmployeeResource\Pages\ViewEmployee;
use App\Filament\Resources\TeamResource\Pages\EditTeam;
use App\Filament\Resources\TeamResource\Pages\ViewTeam;
use App\Filament\Resources\TeamResource\RelationManagers\MembersTodayRelationManager;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Notifications\TeamTicketNotification;
use App\Services\PersonnelEventHandler;
use App\Services\TeamTicketNotifier;
use App\Services\TicketActionRules;
use App\Services\TicketWorkflowService;
use App\Services\WorkCalendarEventHandler;
use App\Services\WorkCalendarService;
use App\Services\WorkingTimeCalculator;
use App\Support\SlaSummary;
use App\Support\TeamClock;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * GYS.HR's work calendar (hr.work-calendar.changed.v1): stored per person
 * and company, and a person's SLA time counted on their own working hours.
 */
class WorkCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '0b8f6a3e-1d2c-4e5f-9a8b-7c6d5e4f3a21';

    private Company $company;

    private int $version = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 15 December 2026, 07:00 in Istanbul.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 07:00:00', 'Europe/Istanbul'));
        config(['hr.kafka.tenant_id' => self::TENANT]);
        $this->seed(PermissionSeeder::class);
        $this->company = Company::factory()->create(['external_id' => (string) Str::uuid()]);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(): array
    {
        $email = fake()->unique()->safeEmail();
        $employee = Employee::factory()->create(['email' => $email, 'status' => ActiveStatusEnum::ACTIVE, 'company_id' => $this->company->id, 'personnel_id' => (string) Str::uuid()]);

        return [$employee, User::factory()->create(['email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE])];
    }

    /**
     * A day shift 08:30–18:00 with a lunch break.
     *
     * @return array<string, mixed>
     */
    private function dayShift(string $date, string $type = 'WORK'): array
    {
        return [
            'date' => $date, 'isWorkingDay' => true, 'isOnLeave' => $type === 'LEAVE', 'isHoliday' => false,
            'shift' => ['name' => 'Gündüz', 'startTime' => '08:30', 'endTime' => '18:00', 'crossesMidnight' => false, 'netWorkingMinutes' => 480],
            'intervals' => [
                ['start' => '08:30', 'end' => '12:00', 'type' => $type],
                ['start' => '12:00', 'end' => '13:00', 'type' => 'BREAK'],
                ['start' => '13:00', 'end' => '18:00', 'type' => $type],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $days
     * @param  array<string, mixed>  $envelope
     */
    private function send(Employee $employee, array $days, array $envelope = [], ?int $version = null): string
    {
        $dates = array_column($days, 'date');

        return app(WorkCalendarEventHandler::class)->handle(json_encode(array_merge([
            'eventId' => (string) Str::uuid(),
            'eventType' => WorkCalendarEventHandler::EVENT_TYPE,
            'schemaVersion' => 1,
            'occurredAt' => '2026-12-15T05:00:00Z',
            'tenantId' => self::TENANT,
            'companyId' => $this->company->external_id,
            'data' => [
                'personnelId' => $employee->personnel_id,
                'calendarVersion' => $version ?? ++$this->version,
                'timeZone' => 'Europe/Istanbul',
                'effectiveFrom' => min($dates),
                'effectiveTo' => max($dates),
                'days' => $days,
            ],
        ], $envelope)));
    }

    private function calendar(): WorkCalendarService
    {
        $this->app->forgetScopedInstances();

        return new WorkCalendarService;
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Europe/Istanbul');
    }

    // ── The feed ────────────────────────────────────────────────────────

    public function test_days_are_stored_with_intervals_in_utc_and_a_night_shift_crosses_midnight(): void
    {
        [$employee] = $this->person();

        $this->assertSame(PersonnelEventHandler::PROCESSED, $this->send($employee, [
            $this->dayShift('2026-12-15'),
            ['date' => '2026-12-16', 'isWorkingDay' => true, 'isOnLeave' => false, 'isHoliday' => false,
                'shift' => ['name' => 'Gece', 'startTime' => '22:00', 'endTime' => '06:00', 'crossesMidnight' => true, 'netWorkingMinutes' => 450],
                'intervals' => [
                    ['start' => '22:00', 'end' => '02:00', 'type' => 'WORK'],
                    ['start' => '02:00', 'end' => '02:30', 'type' => 'BREAK'],
                    ['start' => '02:30', 'end' => '06:00', 'type' => 'WORK'],
                    ['start' => '06:00', 'end' => '06:30', 'type' => 'SOMETHING_NEW'],
                ]],
        ]));

        $night = DB::table('work_calendar_intervals')->where('date', '2026-12-16')->orderBy('starts_at')->get();
        // 22:00 Istanbul = 19:00 UTC on the 16th; 02:30–06:00 is on the 17th.
        $this->assertSame('2026-12-16 19:00:00', $night[0]->starts_at);
        $this->assertSame('2026-12-16 23:00:00', $night[0]->ends_at);
        $this->assertSame('2026-12-16 23:30:00', $night[2]->starts_at);
        $this->assertSame('2026-12-17 03:00:00', $night[2]->ends_at);
        // The 17th has no plan of its own: its hours up to 06:30 belong to
        // the night shift (break and the unknown interval included, never
        // counted as work), the rest follows the 7/24 team.
        $this->assertSame(450 + 330, $this->calendar()->workMinutes($employee, $this->at('2026-12-16 00:00'), $this->at('2026-12-17 12:00'), null));
    }

    public function test_an_older_version_a_repeat_or_another_tenant_changes_nothing(): void
    {
        [$employee] = $this->person();
        $this->send($employee, [$this->dayShift('2026-12-15')], version: 5);

        $this->assertSame(PersonnelEventHandler::STALE, $this->send($employee, [$this->dayShift('2026-12-15', 'LEAVE')], version: 4));
        $this->assertSame(PersonnelEventHandler::IGNORED, $this->send($employee, [$this->dayShift('2026-12-15', 'LEAVE')], ['tenantId' => (string) Str::uuid()], 9));
        $this->assertFalse((bool) DB::table('work_calendar_days')->value('is_on_leave'));

        // A newer one replaces the range as a whole.
        $this->send($employee, [$this->dayShift('2026-12-15', 'LEAVE')], version: 6);
        $this->assertTrue((bool) DB::table('work_calendar_days')->value('is_on_leave'));
        $this->assertSame(0, DB::table('work_calendar_intervals')->where('type', 'WORK')->count());
    }

    public function test_a_broken_message_is_refused(): void
    {
        [$employee] = $this->person();

        $this->expectException(InvalidPersonnelMessageException::class);
        $this->send($employee, [$this->dayShift('2026-12-15')], ['companyId' => 'yok']);
    }

    // ── A person's time ─────────────────────────────────────────────────

    public function test_only_work_time_counts_and_days_without_a_plan_follow_the_team(): void
    {
        [$employee] = $this->person();
        $calendar = $this->calendar();
        $this->assertNull($calendar->workMinutes($employee, $this->at('2026-12-15 08:00'), $this->at('2026-12-15 20:00'), null));

        $this->send($employee, [$this->dayShift('2026-12-15')]);
        $calendar = $this->calendar();

        // 08:30–12:00 and 13:00–18:00; the break does not count.
        $this->assertSame(510, $calendar->workMinutes($employee, $this->at('2026-12-15 08:00'), $this->at('2026-12-15 20:00'), null));
        // The 16th has no plan: the team's 7/24 calendar counts its 24 hours.
        $this->assertSame(510 + 1440, $calendar->workMinutes($employee, $this->at('2026-12-15 00:00'), $this->at('2026-12-17 00:00'), null));
    }

    public function test_the_holders_own_clock_runs_only_on_their_shift_and_stops_on_hold(): void
    {
        [$requesterEmployee, $requester] = $this->person();
        [$supervisorEmployee, $supervisor] = $this->person();
        [$techEmployee, $tech] = $this->person();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisorEmployee->id]);
        $team->members()->attach($techEmployee->id);
        $this->send($techEmployee, [$this->dayShift('2026-12-15')]);
        Notification::fake();
        $workflow = app(TicketWorkflowService::class);

        $ticket = $workflow->startWork($workflow->assign($workflow->open($requester, $team, TaskPriorityEnum::Low, 'Arıza'), $techEmployee, $supervisor), $tech);

        // 07:00–09:00: only 08:30–09:00 is the holder's time.
        $this->travelTo($this->at('2026-12-15 09:00'));
        $this->app->forgetScopedInstances();
        $cycle = $ticket->fresh()->currentCycle;
        $this->assertSame($cycle->targetMinutes() - 30, $workflow->personalMinutesLeft($cycle));

        // On hold 09:00–10:00, then working again until 11:00: 30 + 60.
        $workflow->hold($ticket->fresh(), $tech, 'awaiting_parts', 'Parça');
        $this->travelTo($this->at('2026-12-15 10:00'));
        $workflow->resume($ticket->fresh(), $tech);
        $this->travelTo($this->at('2026-12-15 11:00'));
        $this->app->forgetScopedInstances();
        $cycle = $ticket->fresh()->currentCycle;
        $this->assertSame($cycle->targetMinutes() - 90, $workflow->personalMinutesLeft($cycle));
        $this->assertSame(1, $cycle->pauses()->count());
    }

    // ── Who is at work ──────────────────────────────────────────────────

    public function test_the_assign_list_and_the_pool_know_who_is_at_work(): void
    {
        [, $requester] = $this->person();
        [$supervisorEmployee] = $this->person();
        [$onShift, $onShiftUser] = $this->person();
        [$onLeave, $onLeaveUser] = $this->person();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisorEmployee->id, 'allow_self_assign' => true]);
        $team->members()->attach([$onShift->id, $onLeave->id]);
        $this->send($onShift, [$this->dayShift('2026-12-15')]);
        $this->send($onLeave, [$this->dayShift('2026-12-15', 'LEAVE')]);
        $this->travelTo($this->at('2026-12-15 10:00'));
        $this->app->forgetScopedInstances();

        $this->assertStringContainsString(__('ui.availability_leave_day'), TicketActionRules::assigneeLabel($onLeave));
        $this->assertStringNotContainsString(__('ui.availability_leave'), TicketActionRules::assigneeLabel($onShift));

        Notification::fake();
        $ticket = app(TicketWorkflowService::class)->open($requester, $team, TaskPriorityEnum::Low, 'Arıza');
        app(TeamTicketNotifier::class)->dispatch(TeamTicketEventEnum::ResponseWarning, $ticket, null);

        Notification::assertSentTo($onShiftUser, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ResponseWarning);
        Notification::assertNotSentTo($onLeaveUser, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ResponseWarning);
    }

    public function test_nobody_on_a_whole_day_of_leave_can_be_given_work(): void
    {
        [, $requester] = $this->person();
        [$supervisorEmployee, $supervisor] = $this->person();
        [$onLeave] = $this->person();
        [$offShift] = $this->person();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisorEmployee->id]);
        $team->members()->attach([$onLeave->id, $offShift->id]);
        $this->send($onLeave, [$this->dayShift('2026-12-15', 'LEAVE')]);
        $this->send($offShift, [$this->dayShift('2026-12-15')]);
        $this->app->forgetScopedInstances();
        Notification::fake();
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->open($requester, $team, TaskPriorityEnum::Low, 'Arıza');

        $assignable = app(TicketActionRules::class)->assignableEmployees($ticket)->modelKeys();
        $this->assertNotContains($onLeave->id, $assignable);
        $this->assertContains($offShift->id, $assignable);

        $this->assertStringContainsString(__('ui.next_shift_today', ['time' => '08:30']), TicketActionRules::assigneeLabel($offShift));

        // 07:00 is before the shift: off shift may still be given work.
        $this->assertSame($offShift->id, $workflow->assign($ticket, $offShift, $supervisor)->employee_id);

        $this->expectException(TicketWorkflowException::class);
        $workflow->assign($ticket->fresh(), $onLeave, $supervisor);
    }

    public function test_the_supervisor_hears_once_when_someone_on_leave_holds_work(): void
    {
        [, $requester] = $this->person();
        [$supervisorEmployee, $supervisor] = $this->person();
        [$tech] = $this->person();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisorEmployee->id]);
        $team->members()->attach($tech->id);
        $workflow = app(TicketWorkflowService::class);
        $workflow->assign($workflow->open($requester, $team, TaskPriorityEnum::Low, 'Arıza'), $tech, $supervisor);
        $this->send($tech, [$this->dayShift('2026-12-15', 'LEAVE')]);
        Notification::fake();

        $this->assertSame(1, $this->calendar()->reportLeaveWithWork());
        $this->assertSame(0, $this->calendar()->reportLeaveWithWork());
        Notification::assertSentTo($supervisor, DatabaseNotification::class);
    }

    public function test_the_plan_shows_each_day_as_hr_sent_it(): void
    {
        [$employee] = $this->person();
        [$withoutPlan] = $this->person();
        $this->send($employee, [$this->dayShift('2026-12-15'), $this->dayShift('2026-12-16', 'LEAVE')]);

        $plans = $this->calendar()->dayPlans($employee, null, 3);

        $this->assertCount(3, $plans);
        $this->assertTrue($plans[0]['today']);
        $this->assertSame('08:30–18:00 · Gündüz', $plans[0]['label']);
        $this->assertSame('success', $plans[0]['tone']);
        $this->assertSame('Çalışma 08:30–12:00 · Mola 12:00–13:00 · Çalışma 13:00–18:00', $plans[0]['intervals']);
        $this->assertSame(__('ui.shift_day_leave'), $plans[1]['label']);
        $this->assertFalse($plans[2]['known']);
        $this->assertSame(__('ui.shift_day_unknown'), $plans[2]['label']);
        $this->assertSame(__('ui.work_plan_today').': 08:30–18:00 · Gündüz', $this->calendar()->todayLabel($employee));
        $this->assertNull($this->calendar()->dayPlans($withoutPlan));
        $this->assertNull($this->calendar()->todayLabel($withoutPlan));
    }

    public function test_the_person_and_the_team_pages_show_the_plan(): void
    {
        [$member, $viewer] = $this->person();
        [$withoutPlan] = $this->person();
        $team = Team::factory()->create();
        $team->members()->attach([$member->id, $withoutPlan->id]);
        $this->send($member, [$this->dayShift('2026-12-15')]);
        foreach (['view_any_employee', 'view_employee', 'view_all_employees', 'view_any_team', 'view_team'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $viewer->givePermissionTo(['view_any_employee', 'view_employee', 'view_all_employees', 'view_any_team', 'view_team']);
        $this->actingAs($viewer);

        Livewire::test(ViewEmployee::class, ['record' => $member->getKey()])
            ->assertSee(__('ui.work_plan'))
            ->assertSee('08:30–18:00 · Gündüz')
            ->assertSee(__('ui.availability_off'))
            ->assertSee(__('ui.next_shift_today', ['time' => '08:30']));

        Livewire::test(ViewEmployee::class, ['record' => $withoutPlan->getKey()])
            ->assertSee(__('ui.work_plan_none'));

        Livewire::test(MembersTodayRelationManager::class, ['ownerRecord' => $team, 'pageClass' => ViewTeam::class])
            ->assertCanSeeTableRecords([$member, $withoutPlan])
            ->assertTableColumnStateSet('today_plan', '08:30–18:00 · Gündüz', $member)
            ->assertTableColumnStateSet('now', __('ui.availability_off'), $member)
            ->assertTableColumnStateSet('today_plan', __('ui.availability_no_plan'), $withoutPlan);

        $this->assertFalse(MembersTodayRelationManager::canViewForRecord($team, EditTeam::class));
    }

    // ── The team's clock ────────────────────────────────────────────────

    /**
     * A team whose supervisor and members HR plans.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $plans  one list of days per member
     * @return array{0: Team, 1: User, 2: User}
     */
    private function plannedTeam(array $plans, ?array $supervisorDays = null): array
    {
        [, $requester] = $this->person();
        [$supervisorEmployee, $supervisor] = $this->person();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisorEmployee->id]);
        $this->send($supervisorEmployee, $supervisorDays ?? [$this->dayShift('2026-12-15'), $this->dayShift('2026-12-16')]);

        foreach ($plans as $days) {
            [$member] = $this->person();
            $team->members()->attach($member->id);
            $this->send($member, $days);
        }

        $this->app->forgetScopedInstances();
        Notification::fake();

        return [$team->fresh(), $requester, $supervisor];
    }

    /**
     * An evening shift 16:00–23:00.
     *
     * @return array<string, mixed>
     */
    private function eveningShift(string $date): array
    {
        return [
            'date' => $date, 'isWorkingDay' => true, 'isOnLeave' => false, 'isHoliday' => false,
            'shift' => ['name' => 'Akşam', 'startTime' => '16:00', 'endTime' => '23:00', 'crossesMidnight' => false, 'netWorkingMinutes' => 420],
            'intervals' => [['start' => '16:00', 'end' => '23:00', 'type' => 'WORK']],
        ];
    }

    public function test_the_team_clock_runs_only_while_someone_of_the_team_works(): void
    {
        [$team, $requester] = $this->plannedTeam([[$this->dayShift('2026-12-15'), $this->dayShift('2026-12-16')]]);

        // Opened at 07:00, before anyone starts: the clock starts at 08:30.
        $ticket = app(TicketWorkflowService::class)->open($requester, $team, TaskPriorityEnum::Urgent, 'Turnike çalışmıyor.');
        $cycle = $ticket->currentCycle;

        [$response, $resolution] = Team::DEFAULT_SLA_MINUTES[TaskPriorityEnum::Urgent->value];
        $this->assertEquals($this->at('2026-12-15 08:30')->addMinutes($response), $cycle->response_due_at);
        // 08:30–12:00 is 210 minutes; the rest after lunch.
        $this->assertEquals($resolution <= 210
            ? $this->at('2026-12-15 08:30')->addMinutes($resolution)
            : $this->at('2026-12-15 13:00')->addMinutes($resolution - 210), $cycle->resolution_due_at);
    }

    public function test_shifts_of_different_people_add_up(): void
    {
        [$team, $requester] = $this->plannedTeam([
            [$this->dayShift('2026-12-15'), $this->dayShift('2026-12-16')],
            [$this->eveningShift('2026-12-15'), $this->eveningShift('2026-12-16')],
        ]);
        $clock = $team->clock();
        $calculator = app(WorkingTimeCalculator::class);

        $this->assertInstanceOf(TeamClock::class, $clock);
        // Lunch 12–13 is covered by nobody, 16–18 by both, 18–23 by the evening shift.
        $this->assertFalse($calculator->runsAt($clock, $this->at('2026-12-15 12:30')));
        $this->assertTrue($calculator->runsAt($clock, $this->at('2026-12-15 17:00')));
        $this->assertTrue($calculator->runsAt($clock, $this->at('2026-12-15 22:00')));
        $this->assertFalse($calculator->runsAt($clock, $this->at('2026-12-15 23:30')));
        $this->assertFalse($calculator->runsAt($clock, $this->at('2026-12-16 03:00')));
        // 08:30–12:00 + 13:00–23:00 = 210 + 600 minutes.
        $this->assertSame(810, $calculator->workingMinutesBetween($this->at('2026-12-15 00:00'), $this->at('2026-12-16 00:00'), $clock));
    }

    public function test_someone_without_a_plan_works_on_the_team_calendar(): void
    {
        [$team, $requester] = $this->plannedTeam([[$this->dayShift('2026-12-15')]]);
        $team->members()->attach(Employee::factory()->create(['status' => ActiveStatusEnum::ACTIVE])->id);
        $this->app->forgetScopedInstances();

        // No team calendar = around the clock: the unplanned person keeps it running.
        $this->assertTrue(app(WorkingTimeCalculator::class)->runsAt($team->fresh()->clock(), $this->at('2026-12-15 03:00')));
    }

    public function test_a_day_hr_did_not_plan_follows_the_team_calendar(): void
    {
        $officeHours = WorkCalendar::factory()->create();
        [$team] = $this->plannedTeam([[$this->dayShift('2026-12-15')]], [$this->dayShift('2026-12-15')]);
        $team->update(['work_calendar_id' => $officeHours->id]);
        $this->app->forgetScopedInstances();
        $calculator = app(WorkingTimeCalculator::class);
        $clock = $team->fresh()->clock();

        // 16 December has no plan: the team's own office hours count.
        $this->assertSame(
            $calculator->workingMinutesBetween($this->at('2026-12-16 00:00'), $this->at('2026-12-17 00:00'), $officeHours),
            $calculator->workingMinutesBetween($this->at('2026-12-16 00:00'), $this->at('2026-12-17 00:00'), $clock),
        );
    }

    public function test_the_request_shows_that_no_time_passes_while_nobody_works(): void
    {
        [$team, $requester] = $this->plannedTeam([[$this->dayShift('2026-12-15')]]);
        $ticket = app(TicketWorkflowService::class)->open($requester, $team, TaskPriorityEnum::Low, 'Klima.');

        $summary = SlaSummary::for($ticket->fresh());
        $this->assertSame('idle', $summary->state());
        $this->assertStringStartsWith('Çalışma saati dışı', $summary->label());
        $this->assertSame('gray', $summary->tone());

        $this->travelTo($this->at('2026-12-15 10:00'));
        $this->app->forgetScopedInstances();
        $this->assertSame('running', SlaSummary::for($ticket->fresh())->state());
    }

    public function test_new_plans_move_open_deadlines_but_never_a_missed_one(): void
    {
        [$team, $requester] = $this->plannedTeam([[$this->dayShift('2026-12-15'), $this->dayShift('2026-12-16')]]);
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->open($requester, $team, TaskPriorityEnum::Low, 'Klima.');
        $before = $ticket->currentCycle->resolution_due_at;

        // HR adds an evening shift today: more working time, earlier deadline.
        [$evening] = $this->person();
        $team->members()->attach($evening->id);
        $this->send($evening, [$this->eveningShift('2026-12-15'), $this->eveningShift('2026-12-16')]);

        $this->assertSame(1, $workflow->refreshDeadlines());
        $after = $ticket->fresh()->currentCycle->resolution_due_at;
        $this->assertTrue($after->lessThan($before));
        $this->assertEquals($after, $ticket->fresh()->sla_deadline);

        $ticket->currentCycle->forceFill(['resolution_breached' => true])->save();
        $this->assertSame(0, $workflow->refreshDeadlines());
    }

    public function test_the_assignee_off_shift_is_shown_as_standing(): void
    {
        [$team, $requester, $supervisor] = $this->plannedTeam([[$this->dayShift('2026-12-15')]]);
        $workflow = app(TicketWorkflowService::class);
        $tech = $team->members->first();
        $ticket = $workflow->assign($workflow->open($requester, $team, TaskPriorityEnum::Low, 'Klima.'), $tech, $supervisor);

        $this->actingAs($supervisor);
        $supervisor->givePermissionTo(['view_any_team::ticket', 'view_team::ticket']);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertSee('Vardiya dışı · süre durdu')
            ->assertSee(__('ui.sla_idle_state'))
            ->assertSee(__('ui.clock_team_shifts'));
    }
}

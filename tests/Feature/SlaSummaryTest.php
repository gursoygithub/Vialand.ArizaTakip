<?php

namespace Tests\Feature;

use App\Enums\HoldReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Http\Resources\TicketDetailResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Services\FcmService;
use App\Services\TicketActionRules;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * SLA time is only shown while the request is being worked on; a finished
 * request shows its result, a cancelled or rejected one shows nothing.
 */
class SlaSummaryTest extends TestCase
{
    use RefreshDatabase;

    private TicketWorkflowService $workflow;

    private User $requester;

    private User $supervisor;

    private User $tech;

    private Employee $techPerson;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));
        Notification::fake();
        $this->mock(FcmService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull());

        [, $this->requester] = $this->person('talep');
        [$supervisorPerson, $this->supervisor] = $this->person('amir');
        [$this->techPerson, $this->tech] = $this->person('uye');

        $this->team = Team::factory()->create(['supervisor_employee_id' => $supervisorPerson->id]);
        $this->team->members()->attach($this->techPerson->id);
        $this->workflow = app(TicketWorkflowService::class);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(string $name): array
    {
        $email = $name.'@example.com';

        return [Employee::factory()->create(['email' => $email]), User::factory()->create(['email' => $email])];
    }

    private function open(TaskPriorityEnum $priority = TaskPriorityEnum::High): Ticket
    {
        return $this->workflow->open($this->requester, $this->team, $priority, 'Klima su akıtıyor.');
    }

    private function started(): Ticket
    {
        $ticket = $this->workflow->assign($this->open(), $this->techPerson, $this->supervisor);

        return $this->workflow->startWork($ticket, $this->tech);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Ticket $ticket): array
    {
        $request = Request::create('/');
        $request->setUserResolver(fn (): User => $this->requester);

        return (new TicketDetailResource($ticket->fresh()))->toArray($request);
    }

    private function assertNoSla(Ticket $ticket): void
    {
        $data = $this->payload($ticket);

        $this->assertSame(['state' => 'none', 'label' => null, 'tone' => 'gray', 'due_at' => null, 'breached' => false, 'remaining_minutes' => null, 'percent' => null], $data['sla']);
        $this->assertNull($data['sla_cycle']);
        $this->assertNull($data['sla_response']);
        $this->assertNull($data['assignee_label']);
        $this->assertNotContains('comment', $data['actions']);
    }

    public function test_a_cancelled_request_shows_no_sla_even_long_after_the_deadline(): void
    {
        $ticket = $this->workflow->cancel($this->open(), $this->requester, 'Vazgeçtim');

        $this->assertNoSla($ticket);
        $this->travel(5)->days();
        $this->assertNoSla($ticket);
    }

    public function test_a_rejected_request_shows_no_sla(): void
    {
        $this->assertNoSla($this->workflow->reject($this->open(), $this->supervisor, RejectionReasonEnum::Duplicate));
    }

    public function test_cancelled_after_the_deadline_is_not_listed_as_breached(): void
    {
        $late = $this->open();
        $cancelled = $this->open();
        $this->travel(9)->hours();
        $this->workflow->flagResolutionBreach($late->currentCycle()->first());
        $this->workflow->cancel($cancelled, $this->supervisor, 'Gerek kalmadı');

        $this->assertTrue($cancelled->fresh()->sla_breached, 'kept for the reports');
        $this->assertSame([$late->id], Ticket::query()->slaBreached()->pluck('id')->all());
        $this->assertSame([$cancelled->id], Ticket::query()->slaBreached(false)->pluck('id')->all());

        $late->currentCycle()->first()->update(['exempted' => true]);
        $this->assertSame([], Ticket::query()->slaBreached()->pluck('id')->all());
    }

    public function test_a_running_request_counts_down_and_turns_red_when_late(): void
    {
        $ticket = $this->open();
        $this->travel(2)->hours();
        $data = $this->payload($ticket);

        $this->assertSame('running', $data['sla']['state']);
        $this->assertSame(360, $data['sla']['remaining_minutes']);
        $this->assertSame(25, $data['sla']['percent']);
        $this->assertSame('overdue', $data['sla_response']['state']);
        $this->assertNotNull($data['sla_cycle']);

        $this->travel(7)->hours();
        $data = $this->payload($ticket);
        $this->assertTrue($data['sla']['breached']);
        $this->assertSame('danger', $data['sla']['tone']);
        $this->assertStringContainsString('gecikti', $data['sla']['label']);
    }

    public function test_only_working_hours_count(): void
    {
        $days = array_fill_keys(['1', '2', '3', '4', '5'], ['start' => '08:30', 'end' => '18:00']);
        $calendar = WorkCalendar::factory()->create(['is_24_7' => false, 'working_hours' => $days]);
        $this->team->update(['work_calendar_id' => $calendar->id]);
        $this->team->refresh();

        $this->travelTo(CarbonImmutable::parse('2026-12-11 17:00:00'));
        $ticket = $this->open();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00'));
        $this->assertSame(420, $this->payload($ticket)['sla']['remaining_minutes'], 'a weekend costs nothing');
    }

    public function test_the_deadline_stands_still_while_on_hold(): void
    {
        $ticket = $this->workflow->hold($this->started(), $this->tech, HoldReasonEnum::AwaitingParts, 'Kompresör bekleniyor.');
        $before = $this->payload($ticket);

        $this->travel(30)->hours();
        $after = $this->payload($ticket);

        $this->assertSame('paused', $after['sla']['state']);
        $this->assertFalse($after['sla']['breached']);
        $this->assertSame($before['sla']['remaining_minutes'], $after['sla']['remaining_minutes']);
        $this->assertSame(
            $before['sla']['remaining_minutes'],
            (int) now()->diffInMinutes(CarbonImmutable::parse($after['sla']['due_at'])),
        );
        $this->assertSame($after['sla']['due_at'], $after['sla_cycle']['resolution_due_at']);
    }

    public function test_a_resolved_request_shows_its_result_and_the_clock_returns_when_refused(): void
    {
        $ticket = $this->workflow->resolve($this->started(), $this->tech, 'Tamam');
        $this->travel(40)->hours();
        $data = $this->payload($ticket);

        $this->assertSame('on_time', $data['sla']['state']);
        $this->assertNull($data['sla']['due_at']);
        $this->assertNull($data['sla_cycle']);
        $this->assertSame('met', $data['sla_response']['state']);
        $this->assertSame('Zamanında', TeamTicketResource::slaLabel($ticket));
        $this->assertContains('comment', $data['actions']);

        $ticket = $this->workflow->rejectResolution($ticket, $this->requester, 'Hâlâ akıtıyor');
        $this->assertSame('running', $this->payload($ticket)['sla']['state']);
    }

    public function test_notes_end_when_a_closed_request_can_no_longer_be_reopened(): void
    {
        $ticket = $this->workflow->confirm($this->workflow->resolve($this->started(), $this->tech, 'Tamam'), $this->requester, 5);
        $rules = app(TicketActionRules::class);

        $this->assertSame(TaskStatusEnum::CLOSED, $ticket->status);
        $this->assertSame(5, $this->payload($ticket)['satisfaction_score']);
        $this->assertTrue($rules->allows(TicketActionRules::COMMENT, $ticket, $this->requester));

        $this->travel(8)->days();
        $this->assertFalse($rules->allows(TicketActionRules::COMMENT, $ticket->fresh(), $this->requester));
    }

    public function test_history_tells_a_note_from_a_step(): void
    {
        $history = collect($this->payload($this->workflow->cancel($this->open(), $this->requester, 'Test'))['history']);

        $this->assertSame([false, false], $history->pluck('is_comment')->all(), 'the cancel reason is not a comment');
    }
}

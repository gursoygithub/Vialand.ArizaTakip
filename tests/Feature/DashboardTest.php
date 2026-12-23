<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Filament\Widgets\DashboardWelcome;
use App\Filament\Widgets\MyOpenRequests;
use App\Filament\Widgets\MyRequestQueue;
use App\Models\Employee;
use App\Models\HoldReason;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\User;
use App\Services\FcmService;
use App\Services\TicketActionRules;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use App\Support\MyWork;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * "Genel Bakış": what waits for whom, and that numbers and list agree.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private TicketWorkflowService $workflow;

    private User $requester;

    private User $supervisor;

    private User $ali;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull());

        $this->requester = $this->person('İPEK NAZ KAYA');
        $this->supervisor = $this->person('BT AMİRİ');
        $this->ali = $this->person('ALİ YILMAZ');
        $this->team = Team::factory()->create(['name' => 'BT Destek', 'supervisor_employee_id' => $this->supervisor->employee->id]);
        $this->team->members()->attach($this->ali->employee->id);
        $this->workflow = app(TicketWorkflowService::class);
    }

    private function person(string $name): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE]);
        $user = User::factory()->create(['name' => $name, 'email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);
        $user->assignRole('default');

        return $user;
    }

    private function open(string $title = 'Yazıcı'): Ticket
    {
        return $this->workflow->open($this->requester, $this->team, TaskPriorityEnum::Medium, 'Çalışmıyor.', [], ['title' => $title]);
    }

    private function started(string $title = 'Yazıcı'): Ticket
    {
        return $this->workflow->startWork($this->workflow->assign($this->open($title), $this->ali->employee, $this->supervisor), $this->ali);
    }

    private function asking(): Ticket
    {
        $reason = HoldReason::query()->where('waits_for_requester', true)->value('code');

        return $this->workflow->hold($this->started('Soru sorulan'), $this->ali, $reason, 'Hangi yazıcı?');
    }

    private function waitingFor(User $approver): Ticket
    {
        $ticket = $this->open('Onay bekleyen');
        TicketApproval::query()->create(['ticket_id' => $ticket->id, 'level' => 1, 'status' => TicketApproval::PENDING, 'source' => TicketApproval::SOURCE_FALLBACK])
            ->candidates()->create(['employee_id' => $approver->employee->id]);
        $ticket->forceFill(['status' => TaskStatusEnum::PENDING_APPROVAL])->save();

        return $ticket;
    }

    public function test_every_kind_of_work_is_counted_once_and_the_list_shows_exactly_it(): void
    {
        $answer = $this->asking();
        $confirm = $this->workflow->resolve($this->started('Çözülen'), $this->ali, 'Tamam.');
        $working = $this->started('Süren');
        $pool = $this->open('Havuzdaki');
        $approver = $this->person('ONAY VEREN');
        $approve = $this->waitingFor($approver);

        $expected = [
            [$this->requester, [MyWork::ANSWER => [$answer], MyWork::CONFIRM => [$confirm]]],
            [$this->ali, [MyWork::ASSIGNED => [$answer, $working], MyWork::POOL => [$pool]]],
            [$this->supervisor, [MyWork::POOL => [$pool]]],
            [$approver, [MyWork::APPROVE => [$approve]]],
            [$this->person('İLGİSİZ KİŞİ'), []],
        ];

        foreach ($expected as [$user, $groups]) {
            $this->app->forgetScopedInstances();
            $this->actingAs($user);
            $counts = (new MyWork($user))->counts();
            $this->assertSame(array_merge(array_fill_keys(MyWork::GROUPS, 0), array_map('count', $groups)), $counts, $user->name);

            $list = Livewire::test(MyRequestQueue::class)->assertCountTableRecords(array_sum($counts));

            foreach ($groups as $group => $tickets) {
                $list->dispatch('show-work', group: $group)
                    ->assertCanSeeTableRecords($tickets)
                    ->assertCountTableRecords($counts[$group]);

                foreach ($tickets as $ticket) {
                    $this->assertSame($group, MyWork::groupOf($ticket->fresh(), $user));
                }
            }

            $list->dispatch('show-work', group: 'nonsense')->assertCountTableRecords(array_sum($counts));
        }
    }

    public function test_the_groups_are_what_the_person_may_really_do(): void
    {
        $answer = $this->asking();
        $confirm = $this->workflow->resolve($this->started(), $this->ali, 'Tamam.');
        $approver = $this->person('ONAY VEREN');
        $approve = $this->waitingFor($approver);

        $this->assertTrue(app(TicketCommentService::class)->mayAnswerHold($answer->fresh(), $this->requester));
        $this->assertTrue(app(TicketActionRules::class)->allows(TicketActionRules::CONFIRM, $confirm->fresh(), $this->requester));
        $this->assertTrue(app(TicketActionRules::class)->allows(TicketActionRules::APPROVE, $approve->fresh(), $approver));
    }

    public function test_an_ordinary_employee_is_welcomed_and_can_start(): void
    {
        $this->actingAs($this->requester);

        $this->get('/')->assertOk()
            ->assertSee('Günaydın, İpek')
            ->assertSee(__('ui.work_nothing'))
            ->assertSee(__('ui.new_request'))
            ->assertSee(__('ui.how_1_title'))
            ->assertDontSee(__('ui.work_report'))
            ->assertDontSee(__('ui.dashboard_compliance'));
    }

    public function test_own_requests_show_how_far_they_are_and_nobody_elses(): void
    {
        $this->started('Benim işim');
        $closed = $this->workflow->confirm($this->workflow->resolve($this->started('Biten iş'), $this->ali, 'Tamam.'), $this->requester);
        $this->assertSame(TaskStatusEnum::CLOSED, $closed->status);

        $this->actingAs($this->requester);
        $page = Livewire::test(MyOpenRequests::class);
        parse_str((string) parse_url($page->viewData('allUrl'), PHP_URL_QUERY), $link);
        Livewire::withQueryParams($link)->test(ListTeamTickets::class)->assertCountTableRecords(1);
        $this->assertLessThan(MyRequestQueue::getSort(), MyOpenRequests::getSort(), 'no team: own requests first');
        $page->assertSee('Benim işim')->assertSee('ALİ YILMAZ')->assertDontSee('Biten iş')->assertViewHas('total', 1);

        $this->actingAs($this->supervisor);
        $this->assertGreaterThan(MyRequestQueue::getSort(), MyOpenRequests::getSort(), 'team people: work first');
        Livewire::test(MyOpenRequests::class)->assertDontSee('Benim işim')->assertViewHas('total', 0);

        foreach ([[TaskStatusEnum::PENDING_APPROVAL, 1], [TaskStatusEnum::OPEN, 1], [TaskStatusEnum::ASSIGNED, 2], [TaskStatusEnum::IN_PROGRESS, 3], [TaskStatusEnum::ON_HOLD, 3], [TaskStatusEnum::RESOLVED, 4]] as [$status, $step]) {
            $this->assertSame($step, MyOpenRequests::step($status), $status->name);
        }
    }

    public function test_names_are_written_in_turkish_and_greetings_follow_the_clock(): void
    {
        foreach (['İPEK NAZ' => 'İpek', 'IŞIL KAYA' => 'Işıl', 'ŞÜKRÜ' => 'Şükrü', 'Ayşe Kaya' => 'Ayşe', '' => ''] as $name => $first) {
            $this->assertSame($first, DashboardWelcome::firstName($name));
        }

        $this->actingAs($this->requester);
        foreach (['04:59' => 'İyi akşamlar', '05:00' => 'Günaydın', '12:00' => 'İyi günler', '18:00' => 'İyi akşamlar'] as $time => $greeting) {
            $this->travelTo(CarbonImmutable::parse('2026-12-23 '.$time));
            Livewire::test(DashboardWelcome::class)->assertSee($greeting);
        }
    }
}

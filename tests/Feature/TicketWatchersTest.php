<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Resources\TeamTicketResource\Pages\CreateTeamTicket;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Notifications\TeamTicketNotification;
use App\Notifications\TicketCommentNotification;
use App\Services\FcmService;
use App\Services\TeamTicketNotifier;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class TicketWatchersTest extends TestCase
{
    use RefreshDatabase;

    private TicketType $type;

    private Team $team;

    private User $requester;

    private User $supervisor;

    private User $tech;

    private User $manager;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00'));
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull();
        });

        $this->requester = $this->person()[1];
        [$supervisorEmployee, $this->supervisor] = $this->person();
        [$techEmployee, $this->tech] = $this->person();
        $this->manager = $this->person()[1];
        $this->outsider = $this->person()[1];

        $this->type = TicketType::factory()->create([
            'name' => 'IT Destek',
            'location_requirement' => LocationRequirementEnum::Hidden,
            'form_fields' => [
                ['key' => 'device_kind', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Select->value, 'options' => ['Bilgisayar', 'Yazılım / Hesap'], 'cc_required_options' => ['Yazılım / Hesap'], 'required' => true],
            ],
        ]);
        $this->team = Team::factory()->create([
            'ticket_type_id' => $this->type->id,
            'supervisor_employee_id' => $supervisorEmployee->id,
        ]);
        $this->team->members()->attach($techEmployee->id);

        $this->actingAs($this->requester);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(): array
    {
        $email = fake()->unique()->safeEmail();
        $user = User::factory()->create([
            'email' => $email,
            'username' => 'u'.fake()->unique()->numerify('#######'),
            'status' => UserStatusEnum::ACTIVE,
        ]);
        $user->givePermissionTo(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket']);

        return [Employee::factory()->create(['email' => $email, 'status' => ActiveStatusEnum::ACTIVE]), $user];
    }

    /**
     * @param  array<int, int>  $watcherIds
     */
    private function open(array $watcherIds = [], string $topic = 'Bilgisayar'): Ticket
    {
        return app(TicketWorkflowService::class)->open(
            $this->requester, $this->team, TaskPriorityEnum::Medium, 'Bilgisayar açılmıyor.', ['device_kind' => $topic], [], $watcherIds,
        );
    }

    private function createForm(array $data): Testable
    {
        return Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(array_merge(['team_id' => $this->team->id, 'title' => 'Test konusu', 'description' => 'Muhasebe programına yetki gerekiyor.'], $data))
            ->call('create')
            ->callMountedAction();
    }

    // ── Creating ────────────────────────────────────────────────────────

    public function test_requester_adds_people_to_keep_informed(): void
    {
        Notification::fake();

        $this->createForm(['custom_fields' => ['device_kind' => 'Bilgisayar'], 'watchers' => [$this->manager->employee->id]])
            ->assertHasNoFormErrors();

        $ticket = Ticket::whereNotNull('team_id')->sole();
        $this->assertSame([$this->manager->employee->id], $ticket->watchers()->pluck('employees.id')->all());
        $this->assertSame($this->requester->id, $ticket->watchers()->first()->pivot->added_by);
    }

    public function test_cc_is_required_for_marked_topics_only(): void
    {
        $this->createForm(['custom_fields' => ['device_kind' => 'Yazılım / Hesap'], 'watchers' => []])
            ->assertHasFormErrors(['watchers' => 'required']);

        Notification::fake();
        $this->createForm(['custom_fields' => ['device_kind' => 'Bilgisayar'], 'watchers' => []])
            ->assertHasNoFormErrors();
    }

    public function test_cc_can_be_required_for_every_request_of_a_type(): void
    {
        $this->type->update(['cc_required' => true]);

        $this->expectException(TicketWorkflowException::class);
        $this->expectExceptionMessage(__('ui.workflow_watchers_required'));

        $this->open();
    }

    public function test_person_without_email_cannot_be_kept_informed(): void
    {
        $noEmail = Employee::factory()->create(['name' => 'MAİLSİZ KİŞİ', 'email' => '', 'status' => ActiveStatusEnum::ACTIVE]);

        try {
            $this->open([$noEmail->id]);
            $this->fail('A CC without e-mail must be refused.');
        } catch (TicketWorkflowException $exception) {
            $this->assertSame('watchers', $exception->field);
            $this->assertStringContainsString('MAİLSİZ KİŞİ', $exception->getMessage());
        }

        $this->assertSame(0, Ticket::count());
    }

    public function test_requester_is_never_their_own_cc(): void
    {
        Notification::fake();

        $ticket = $this->open([$this->requester->employee->id, $this->manager->employee->id]);

        $this->assertSame([$this->manager->employee->id], $ticket->watchers()->pluck('employees.id')->all());
    }

    public function test_cc_starts_empty_on_every_new_request(): void
    {
        Notification::fake();
        $this->open([$this->manager->employee->id]);

        Livewire::test(CreateTeamTicket::class)
            ->assertFormSet(['watchers' => []]);
    }

    // ── Seeing and taking part ──────────────────────────────────────────

    public function test_cc_person_sees_the_whole_request_and_may_add_notes_only(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id]);

        $this->assertTrue(Ticket::visibleInTeamWorkflow($this->manager)->whereKey($ticket->id)->exists());
        $this->assertFalse(Ticket::visibleInTeamWorkflow($this->outsider)->whereKey($ticket->id)->exists());

        $this->actingAs($this->manager);
        $this->get(TeamTicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertSee(__('ui.watchers'))
            ->assertSee($this->manager->employee->name);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('addComment')
            ->assertActionHidden('assign')
            ->assertActionHidden('selfAssign')
            ->assertActionHidden('cancel');

        Livewire::test(ListTeamTickets::class)
            ->set('activeTab', 'watching')
            ->assertCanSeeTableRecords([$ticket]);
    }

    public function test_notes_reach_the_cc_person(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id]);

        app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Yöneticim bilgilendirildi.');

        Notification::assertSentTo($this->manager, TicketCommentNotification::class);
    }

    // ── Notifications ───────────────────────────────────────────────────

    public function test_notes_reach_the_supervisor_while_nobody_has_the_request(): void
    {
        $ticket = $this->open();
        Notification::fake();

        app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Ek bilgi.');

        Notification::assertSentTo($this->supervisor, TicketCommentNotification::class);
        Notification::assertNotSentTo($this->requester, TicketCommentNotification::class);
    }

    public function test_notes_reach_the_local_administrator(): void
    {
        $admin = User::factory()->create(['username' => config('app.admin.username')]);
        $ticket = $this->open();
        $ticket->forceFill(['created_by' => $admin->id])->saveQuietly();
        Notification::fake();

        app(TicketCommentService::class)->addComment($ticket->fresh(), $this->supervisor, 'Bakıyoruz.');

        Notification::assertSentTo($admin, TicketCommentNotification::class);
    }

    public function test_cc_person_is_mailed_on_opening_and_outcome_and_belled_in_between(): void
    {
        Notification::fake();
        $workflow = app(TicketWorkflowService::class);

        $ticket = $this->open([$this->manager->employee->id]);
        $ticket = $workflow->assign($ticket, $this->tech->employee, $this->supervisor);
        $ticket = $workflow->startWork($ticket, $this->tech);
        $workflow->resolve($ticket, $this->tech, 'Yetki verildi.');

        $channels = fn (TeamTicketEventEnum $event): ?array => Notification::sent($this->manager, TeamTicketNotification::class)
            ->first(fn (TeamTicketNotification $notification): bool => $notification->event === $event)?->channels;

        $this->assertSame(['database', 'mail'], $channels(TeamTicketEventEnum::Opened));
        $this->assertSame(['database'], $channels(TeamTicketEventEnum::Assigned));
        $this->assertSame(['database', 'mail'], $channels(TeamTicketEventEnum::Resolved));
    }

    public function test_sla_matters_stay_inside_the_team(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id]);

        app(TeamTicketNotifier::class)->slaBreached($ticket->currentCycle);

        Notification::assertNotSentTo($this->manager, TeamTicketNotification::class,
            fn (TeamTicketNotification $notification): bool => $notification->event === TeamTicketEventEnum::SlaBreached);
    }

    public function test_cc_person_without_an_account_still_gets_the_mails(): void
    {
        Notification::fake();
        $neverLoggedIn = Employee::factory()->create(['email' => 'yonetici@example.com', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->open([$neverLoggedIn->id]);

        Notification::assertSentOnDemand(TeamTicketNotification::class,
            fn (TeamTicketNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'yonetici@example.com'
                && $notification->event === TeamTicketEventEnum::Opened
                && $channels === ['mail']);
    }

    // ── Waiting for an approval ─────────────────────────────────────────

    public function test_waiting_for_an_approval_pauses_the_clock_and_needs_a_note(): void
    {
        Notification::fake();
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->startWork($workflow->assign($this->open(), $this->tech->employee, $this->supervisor), $this->tech);

        try {
            $workflow->hold($ticket, $this->tech, 'awaiting_approval');
            $this->fail('A note is required.');
        } catch (TicketWorkflowException $exception) {
            $this->assertSame(__('ui.workflow_reason_required'), $exception->getMessage());
        }

        $ticket = $workflow->hold($ticket->fresh(), $this->tech, 'awaiting_approval', 'Finans müdürünün onayı bekleniyor.');

        $this->assertSame(TaskStatusEnum::ON_HOLD, $ticket->status);
        $this->assertSame('awaiting_approval', $ticket->hold_reason);
        $this->assertNotNull($ticket->currentCycle->paused_since);
    }

    // ── Wording by reader ───────────────────────────────────────────────

    public function test_each_reader_gets_their_own_words(): void
    {
        Notification::fake();
        $workflow = app(TicketWorkflowService::class);

        $ticket = $this->open([$this->manager->employee->id]);
        $workflow->assign($ticket, $this->tech->employee, $this->supervisor);

        $sent = fn (User $user, TeamTicketEventEnum $event): ?TeamTicketNotification => Notification::sent($user, TeamTicketNotification::class)
            ->first(fn (TeamTicketNotification $notification): bool => $notification->event === $event);
        $title = fn (?TeamTicketNotification $notification): ?string => $notification?->toDatabase($this->requester)['title'] ?? null;

        $this->assertStringEndsWith('Ekibinize yeni talep', $title($sent($this->supervisor, TeamTicketEventEnum::Opened)));
        $this->assertStringEndsWith('Talebiniz alındı', $title($sent($this->requester, TeamTicketEventEnum::Opened)));
        $this->assertStringEndsWith('Bilgilendirildiğiniz yeni talep', $title($sent($this->manager, TeamTicketEventEnum::Opened)));
        $this->assertStringEndsWith('Size talep atandı', $title($sent($this->tech, TeamTicketEventEnum::Assigned)));
        $this->assertStringEndsWith('Talebiniz atandı', $title($sent($this->requester, TeamTicketEventEnum::Assigned)));
        $this->assertStringEndsWith('Talep atandı', $title($sent($this->manager, TeamTicketEventEnum::Assigned)));
    }

    public function test_cc_mail_does_not_ask_to_assign(): void
    {
        Notification::fake();
        $neverLoggedIn = Employee::factory()->create(['email' => 'yonetici@example.com', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->open([$neverLoggedIn->id]);

        Notification::assertSentOnDemand(TeamTicketNotification::class,
            fn (TeamTicketNotification $notification): bool => $notification->audience === TeamTicketEventEnum::AUDIENCE_WATCHER
                && $notification->toMail(new AnonymousNotifiable)->subject === $notification->ticket->ticket_no.' — Bilgilendirildiğiniz yeni talep');
    }

    // ── CC while the request runs ───────────────────────────────────────

    public function test_requester_adds_a_person_later_and_they_are_told(): void
    {
        Notification::fake();
        $ticket = $this->open();

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('addWatchers')
            ->callAction('addWatchers', ['watchers' => [$this->manager->employee->id]])
            ->assertHasNoActionErrors();

        $this->assertSame([$this->manager->employee->id], $ticket->watchers()->pluck('employees.id')->all());
        $this->assertSame($this->requester->id, $ticket->watchers()->first()->pivot->added_by);
        $this->assertTrue(Ticket::visibleInTeamWorkflow($this->manager)->whereKey($ticket->id)->exists());

        $history = $ticket->statusHistories()->reorder('id', 'desc')->first();
        $this->assertSame('watchers', $history->kind);
        $this->assertSame(__('ui.history_watchers_added', ['names' => $this->manager->employee->name]), $history->note);

        Notification::assertSentTo($this->manager, TeamTicketNotification::class,
            fn (TeamTicketNotification $notification): bool => $notification->event === TeamTicketEventEnum::WatcherAdded
                && $notification->channels === ['database', 'mail']);
        Notification::assertNotSentTo($this->requester, TeamTicketNotification::class,
            fn (TeamTicketNotification $notification): bool => $notification->event === TeamTicketEventEnum::WatcherAdded);
    }

    public function test_person_without_account_added_later_is_mailed(): void
    {
        Notification::fake();
        $ticket = $this->open();
        $neverLoggedIn = Employee::factory()->create(['email' => 'yonetici@example.com', 'status' => ActiveStatusEnum::ACTIVE]);

        app(TicketWorkflowService::class)->addWatchers($ticket, $this->requester, [$neverLoggedIn->id]);

        Notification::assertSentOnDemand(TeamTicketNotification::class,
            fn (TeamTicketNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'yonetici@example.com'
                && $notification->event === TeamTicketEventEnum::WatcherAdded);
    }

    public function test_who_may_add_and_take_off_cc_people(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id]);
        $workflow = app(TicketWorkflowService::class);

        $this->assertTrue($workflow->canAddWatchers($ticket, $this->supervisor));
        $this->assertFalse($workflow->canAddWatchers($ticket, $this->tech));
        $this->assertFalse($workflow->canAddWatchers($ticket, $this->outsider));

        // Whoever holds the request adds people, and takes off only their own.
        $assigned = $workflow->assign($ticket, $this->tech->employee, $this->supervisor);
        $this->assertTrue($workflow->canAddWatchers($assigned, $this->tech));
        $this->assertSame([], $workflow->removableWatchers($assigned, $this->tech)->pluck('id')->all());

        $this->actingAs($this->tech);
        Livewire::test(ViewTeamTicket::class, ['record' => $assigned->id])
            ->assertActionVisible('addWatchers')
            ->assertActionHidden('removeWatcher');

        $workflow->addWatchers($assigned, $this->tech, [$this->outsider->employee->id]);
        $this->assertSame([$this->outsider->employee->id], $workflow->removableWatchers($assigned->fresh(), $this->tech)->pluck('id')->all());

        // The requester's CC person stays out of their reach.
        try {
            $workflow->removeWatcher($assigned->fresh(), $this->tech, $this->manager->employee->id);
            $this->fail('The assignee took off somebody they had not added.');
        } catch (TicketWorkflowException) {
            $this->assertTrue($assigned->fresh()->watchers()->whereKey($this->manager->employee->id)->exists());
        }

        $workflow->removeWatcher($assigned->fresh(), $this->tech, $this->outsider->employee->id);
        $this->assertFalse($assigned->fresh()->watchers()->whereKey($this->outsider->employee->id)->exists());

        // The supervisor and the requester take off anybody.
        $this->assertCount(1, $workflow->removableWatchers($assigned->fresh(), $this->supervisor));
        $this->assertCount(1, $workflow->removableWatchers($assigned->fresh(), $this->requester));
    }

    public function test_nothing_changes_once_the_request_is_over(): void
    {
        Notification::fake();
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->cancel($this->open([$this->manager->employee->id]), $this->requester, 'Gerek kalmadı.');

        $this->assertFalse($workflow->canEditWatchers($ticket, $this->requester));
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionHidden('addWatchers')
            ->assertActionHidden('removeWatcher');
    }

    public function test_adding_the_requester_or_someone_already_there_changes_nothing(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id]);

        try {
            app(TicketWorkflowService::class)->addWatchers($ticket, $this->requester, [$this->manager->employee->id, $this->requester->employee->id]);
            $this->fail('Nothing new to add.');
        } catch (TicketWorkflowException $exception) {
            $this->assertSame(__('ui.workflow_no_new_watchers'), $exception->getMessage());
        }

        $this->assertSame(1, $ticket->watchers()->count());
    }

    public function test_person_without_company_email_cannot_be_added_later(): void
    {
        Notification::fake();
        $ticket = $this->open();
        $personal = Employee::factory()->create(['email' => 'kisi@gmail.com', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->expectException(TicketWorkflowException::class);
        app(TicketWorkflowService::class)->addWatchers($ticket, $this->requester, [$personal->id]);
    }

    public function test_wrong_person_is_taken_off_and_stops_seeing_the_request(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id]);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('removeWatcher')
            ->callAction('removeWatcher', ['employee_id' => $this->manager->employee->id])
            ->assertHasNoActionErrors();

        $this->assertSame(0, $ticket->watchers()->count());
        $this->assertFalse(Ticket::visibleInTeamWorkflow($this->manager)->whereKey($ticket->id)->exists());
        $this->assertSame(__('ui.history_watchers_removed', ['names' => $this->manager->employee->name]), $ticket->statusHistories()->reorder('id', 'desc')->value('note'));

        Notification::fake();
        app(TicketCommentService::class)->addComment($ticket->fresh(), $this->requester, 'Ek bilgi.');
        Notification::assertNotSentTo($this->manager, TicketCommentNotification::class);
    }

    public function test_last_required_cc_stays(): void
    {
        Notification::fake();
        $ticket = $this->open([$this->manager->employee->id], 'Yazılım / Hesap');
        $workflow = app(TicketWorkflowService::class);

        try {
            $workflow->removeWatcher($ticket, $this->requester, $this->manager->employee->id);
            $this->fail('The last required CC must stay.');
        } catch (TicketWorkflowException $exception) {
            $this->assertSame(__('ui.workflow_last_required_watcher'), $exception->getMessage());
        }

        [$other] = $this->person();
        $workflow->addWatchers($ticket, $this->requester, [$other->id]);
        $workflow->removeWatcher($ticket, $this->requester, $this->manager->employee->id);

        $this->assertSame([$other->id], $ticket->watchers()->pluck('employees.id')->all());
    }

    public function test_history_names_the_cc_change_and_not_a_note(): void
    {
        Notification::fake();
        $ticket = $this->open();
        app(TicketWorkflowService::class)->addWatchers($ticket, $this->requester, [$this->manager->employee->id]);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertSee(__('ui.history_watchers'))
            ->assertSee(__('ui.history_watchers_added', ['names' => $this->manager->employee->name]));
    }
}

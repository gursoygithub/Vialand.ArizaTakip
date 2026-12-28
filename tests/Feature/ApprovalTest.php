<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TeamTicketEventEnum;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\TeamTicketResource\Pages\CreateTeamTicket;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Filament\Resources\TicketTypeResource\Pages\EditTicketType;
use App\Http\Resources\TicketListResource;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketType;
use App\Models\User;
use App\Notifications\TeamTicketNotification;
use App\Services\ApprovalService;
use App\Services\DelegationService;
use App\Services\FcmService;
use App\Services\TicketActionRules;
use App\Services\TicketWorkflowService;
use App\Support\CompanyEmail;
use App\Support\TicketListTabs;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Manager approval: the rule sets the levels (type, then the topic picked),
 * HR managers decide (else the approvers of last resort, else the
 * administrators), the team sees the request and its clock starts only
 * after the last approval.
 */
class ApprovalTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $top;

    private OrgUnit $unit;

    private TicketType $type;

    private Team $team;

    private User $requester;

    private User $chief;

    private User $director;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull();
        });

        $this->top = $this->unit('GENEL MÜDÜRLÜK');
        $this->unit = $this->unit('MUHASEBE', $this->top);
        $this->director = $this->account($this->top, 'MEHMET DİREKTÖR', true);
        $this->chief = $this->account($this->unit, 'AYŞE ŞEF', true);
        $this->requester = $this->account($this->unit, 'ALİ PERSONEL');
        $this->supervisor = $this->account($this->unit('BT', $this->top), 'BT AMİRİ', true);

        $this->type = TicketType::factory()->create([
            'name' => 'BT Destek',
            'location_requirement' => LocationRequirementEnum::Hidden,
            'approval_levels' => 0,
            'form_fields' => [[
                'key' => 'topic', 'label' => 'Konu', 'type' => FormFieldTypeEnum::Select->value, 'required' => true,
                'options' => ['Donanım', 'Yetki', 'Lisans'],
                'approval_options_1' => ['Yetki'],
                'approval_options_2' => ['Lisans'],
            ]],
        ]);
        $this->team = Team::factory()->create(['ticket_type_id' => $this->type->id, 'supervisor_employee_id' => $this->supervisor->employee->id]);
    }

    private function unit(string $name, ?OrgUnit $parent = null): OrgUnit
    {
        return OrgUnit::create(['node_id' => (string) Str::uuid(), 'parent_node_id' => $parent?->node_id, 'name' => $name, 'hr_event_at' => '2026-12-01 10:00:00.000000']);
    }

    private function account(OrgUnit $unit, string $name, bool $manager = false): User
    {
        $email = Str::uuid().'@'.CompanyEmail::domains()[0];
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE, 'organization_assignments' => [
            ['organizationNodeId' => $unit->node_id, 'isManager' => $manager, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);
        $user = User::factory()->create(['email' => $email, 'name' => $name, 'username' => 'u'.fake()->unique()->numerify('#######')]);
        $user->givePermissionTo(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket']);

        return $user;
    }

    private function open(string $topic, bool $requestApproval = false): Ticket
    {
        $this->actingAs($this->requester);
        $this->app->forgetScopedInstances();

        return app(TicketWorkflowService::class)->open($this->requester, $this->team, TaskPriorityEnum::Medium, 'Muhasebe programı açılmıyor.', ['topic' => $topic], [], [], false, $requestApproval);
    }

    private function approvals(): ApprovalService
    {
        $this->app->forgetScopedInstances();

        return app(ApprovalService::class);
    }

    public function test_a_topic_without_approval_goes_straight_to_the_team(): void
    {
        $ticket = $this->open('Donanım');

        $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
        $this->assertNotNull($ticket->currentCycle);
        $this->assertSame(0, $ticket->approvals()->count());
    }

    public function test_a_topic_needing_approval_waits_unseen_by_the_team_and_without_a_clock(): void
    {
        $ticket = $this->open('Yetki');

        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, $ticket->status);
        $this->assertNull($ticket->currentCycle);
        $this->assertFalse(Ticket::visibleInTeamWorkflow($this->supervisor)->whereKey($ticket->id)->exists());
        $this->assertTrue(Ticket::visibleInTeamWorkflow($this->chief)->whereKey($ticket->id)->exists());
        $this->assertSame(['AYŞE ŞEF'], TicketApproval::query()->sole()->candidates()->with('employee')->get()->pluck('employee.name')->all());

        Notification::assertSentTo($this->chief, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ApprovalRequested);
        Notification::assertNotSentTo($this->supervisor, TeamTicketNotification::class);
    }

    public function test_the_last_approval_hands_it_to_the_team_and_starts_the_clock(): void
    {
        $ticket = $this->open('Yetki');
        $this->travel(2)->hours();

        $ticket = $this->approvals()->approve($ticket, $this->chief, 'Uygundur.');

        $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
        $this->assertEquals(CarbonImmutable::now(), $ticket->currentCycle->started_at);
        $this->assertTrue(Ticket::visibleInTeamWorkflow($this->supervisor)->whereKey($ticket->id)->exists());
        Notification::assertSentTo($this->supervisor, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::Opened);
        Notification::assertSentTo($this->requester, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ApprovalApproved);
        Notification::assertNotSentTo($this->requester, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::Opened);
    }

    public function test_two_levels_go_up_the_chain(): void
    {
        $ticket = $this->open('Lisans');
        $this->assertSame(2, $ticket->approval_levels);

        $ticket = $this->approvals()->approve($ticket, $this->chief);
        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, $ticket->status);
        $this->assertNull($this->approvals()->decision($ticket, $this->chief));
        $this->assertNotNull($this->approvals()->decision($ticket, $this->director));

        $ticket = $this->approvals()->approve($ticket, $this->director);
        $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
    }

    public function test_the_first_approver_may_send_it_on_but_nobody_lowers_the_rule(): void
    {
        $ticket = $this->approvals()->approve($this->open('Yetki'), $this->chief, null, escalate: true);

        $this->assertSame(2, $ticket->approval_levels);
        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, $ticket->status);
        $this->assertSame(2, $ticket->approvals()->where('status', TicketApproval::PENDING)->value('level'));
    }

    public function test_the_requester_may_ask_for_an_approval_the_rule_does_not_need(): void
    {
        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, $this->open('Donanım', requestApproval: true)->status);
    }

    public function test_a_declined_request_is_closed_and_the_requester_told(): void
    {
        $ticket = $this->open('Yetki');

        try {
            $this->approvals()->decline($ticket, $this->chief, ' ');
            $this->fail('A reason is required.');
        } catch (TicketWorkflowException) {
        }

        $ticket = $this->approvals()->decline($ticket, $this->chief, 'Bütçe yok.');

        $this->assertSame(TaskStatusEnum::REJECTED, $ticket->status);
        $this->assertNull($ticket->currentCycle);
        Notification::assertSentTo($this->requester, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ApprovalDeclined
            && $n->note === 'Bütçe yok.' && $n->audience === TeamTicketEventEnum::AUDIENCE_REQUESTER);
    }

    public function test_nobody_else_decides_and_the_requester_never_approves_their_own(): void
    {
        $ticket = $this->open('Yetki');

        $this->assertNull($this->approvals()->decision($ticket, $this->supervisor));
        $this->assertNull($this->approvals()->decision($ticket, $this->requester));

        $this->expectException(TicketWorkflowException::class);
        $this->approvals()->approve($ticket, $this->supervisor);
    }

    public function test_a_delegate_with_the_approval_right_decides_for_the_manager(): void
    {
        $delegate = $this->account($this->unit, 'VELİ VEKİL');
        $this->chief->givePermissionTo(Permission::findOrCreate(DelegationService::PERMISSION_GRANT, 'web'));
        $this->actingAs($this->chief);
        app(DelegationService::class)->grant($this->chief, [
            'delegate_employee_id' => $delegate->employee->id,
            'rights' => [DelegationService::APPROVE_REQUESTS],
            'notify_mode' => DelegationService::NOTIFY_BOTH,
        ]);

        $ticket = $this->open('Yetki');
        [$approval, $for] = $this->approvals()->decision($ticket, $delegate);
        $this->assertSame($this->chief->employee->id, $for->id);

        $ticket = $this->approvals()->approve($ticket, $delegate);
        $this->assertSame($this->chief->employee->id, TicketApproval::query()->sole()->on_behalf_of_employee_id);
        $this->assertSame([null, $this->chief->employee->id, $this->chief->employee->id], $ticket->statusHistories()->orderBy('id')->pluck('on_behalf_of_employee_id')->all());
        $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
    }

    /**
     * @return array<int, TeamTicketEventEnum>
     */
    private function mailedWithoutAccount(string $email): array
    {
        $events = [];
        Notification::assertSentOnDemand(TeamTicketNotification::class, function (TeamTicketNotification $notice, array $channels, object $notifiable) use ($email, &$events): bool {
            if ($notifiable->routes['mail'] === $email) {
                $events[] = $notice->event;
            }

            return true;
        });

        return $events;
    }

    public function test_a_delegate_who_never_signed_in_is_told_by_mail(): void
    {
        $delegate = Employee::factory()->create(['name' => 'HESAPSIZ VEKİL', 'email' => 'vekil@'.CompanyEmail::domains()[0], 'status' => ActiveStatusEnum::ACTIVE]);
        $this->chief->givePermissionTo(Permission::findOrCreate(DelegationService::PERMISSION_GRANT, 'web'));
        $this->actingAs($this->chief);
        app(DelegationService::class)->grant($this->chief, [
            'delegate_employee_id' => $delegate->id,
            'rights' => [DelegationService::APPROVE_REQUESTS],
            'notify_mode' => DelegationService::NOTIFY_DELEGATE,
        ]);
        Notification::fake();

        $ticket = $this->open('Yetki');
        $this->assertSame([TeamTicketEventEnum::ApprovalRequested], $this->mailedWithoutAccount($delegate->email));
        Notification::assertNotSentTo($this->chief, TeamTicketNotification::class);

        // Asked, so also told when it is withdrawn.
        app(TicketWorkflowService::class)->cancel($ticket, $this->requester, 'Gerek kalmadı.');
        $this->assertSame([TeamTicketEventEnum::ApprovalRequested, TeamTicketEventEnum::Cancelled], $this->mailedWithoutAccount($delegate->email));
    }

    public function test_an_approver_who_never_signed_in_hears_the_whole_story_by_mail(): void
    {
        $unit = $this->unit('SAHA', $this->top);
        $email = 'yeni.sef@'.CompanyEmail::domains()[0];
        Employee::factory()->create(['name' => 'YENİ ŞEF', 'email' => $email, 'keycloak_sub' => (string) Str::uuid(), 'status' => ActiveStatusEnum::ACTIVE, 'organization_assignments' => [
            ['organizationNodeId' => $unit->node_id, 'isManager' => true, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);
        $this->requester = $this->account($unit, 'SAHA ÇALIŞANI');
        $admin = $this->account($this->top, 'BT YÖNETİCİSİ');
        $admin->givePermissionTo(ApprovalService::PERMISSION_OVERRIDE);

        $ticket = $this->open('Yetki');
        $this->approvals()->approve($ticket, $admin, 'Telefonla onay verdi.', override: true);

        $this->assertSame([TeamTicketEventEnum::ApprovalRequested, TeamTicketEventEnum::ApprovalOverridden], $this->mailedWithoutAccount($email));
    }

    public function test_without_an_hr_manager_the_fallback_approver_decides(): void
    {
        $loner = $this->account($this->unit('YALNIZ', null), 'YALNIZ KİŞİ');
        $fallback = $this->account($this->top, 'İK UZMANI');
        $fallback->givePermissionTo(ApprovalService::PERMISSION_FALLBACK);
        $this->actingAs($loner);

        $ticket = app(TicketWorkflowService::class)->open($loner, $this->team, TaskPriorityEnum::Medium, 'Yetki lazım.', ['topic' => 'Yetki']);

        $this->assertSame(TicketApproval::SOURCE_FALLBACK, TicketApproval::query()->sole()->source);
        $this->assertNotNull($this->approvals()->decision($ticket, $fallback));
        $this->assertSame([1 => ['source' => 'fallback', 'names' => ['İK UZMANI']]], $this->approvals()->preview($loner, 1));
    }

    public function test_without_any_approver_the_administrators_decide_and_nothing_is_stopped(): void
    {
        $admin = User::factory()->create(['username' => 'sa2']);
        $admin->assignRole('super_admin');
        $loner = $this->account($this->unit('YALNIZ', null), 'YALNIZ KİŞİ');
        $this->actingAs($loner);

        $ticket = app(TicketWorkflowService::class)->open($loner, $this->team, TaskPriorityEnum::Medium, 'Yetki lazım.', ['topic' => 'Yetki']);

        $this->assertSame(TicketApproval::SOURCE_ADMIN, TicketApproval::query()->sole()->source);
        $this->assertSame(TaskStatusEnum::OPEN, $this->approvals()->approve($ticket, $admin)->status);
    }

    public function test_the_same_person_on_both_levels_approves_once(): void
    {
        $fallback = $this->account($this->top, 'İK UZMANI');
        $fallback->givePermissionTo(ApprovalService::PERMISSION_FALLBACK);
        $loner = $this->account($this->unit('YALNIZ', null), 'YALNIZ KİŞİ');
        $this->actingAs($loner);
        $ticket = app(TicketWorkflowService::class)->open($loner, $this->team, TaskPriorityEnum::Medium, 'Lisans lazım.', ['topic' => 'Lisans']);

        $ticket = $this->approvals()->approve($ticket, $fallback);

        $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
        $this->assertSame([TicketApproval::APPROVED, TicketApproval::APPROVED], TicketApproval::query()->orderBy('level')->pluck('status')->all());
    }

    public function test_the_requester_withdraws_a_waiting_request(): void
    {
        $ticket = $this->open('Yetki');
        $rules = app(TicketActionRules::class);

        $this->assertTrue($rules->allows(TicketActionRules::CANCEL, $ticket, $this->requester));
        $this->assertFalse($rules->allows(TicketActionRules::CANCEL, $ticket, $this->chief));

        $ticket = app(TicketWorkflowService::class)->cancel($ticket, $this->requester, 'Gerek kalmadı.');

        $this->assertSame(TaskStatusEnum::CANCELLED, $ticket->status);
        $this->assertSame(TicketApproval::CANCELLED, TicketApproval::query()->sole()->status);
    }

    public function test_approvers_hear_when_a_waiting_request_is_withdrawn(): void
    {
        $ticket = $this->open('Yetki');
        Notification::fake();

        app(TicketWorkflowService::class)->cancel($ticket, $this->requester, 'Gerek kalmadı.');

        Notification::assertSentTo($this->chief, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::Cancelled
            && in_array('mail', $n->via($this->chief), true)
            && $n->audience === TeamTicketEventEnum::AUDIENCE_APPROVER);
        Notification::assertNotSentTo($this->requester, TeamTicketNotification::class);
        Notification::assertNotSentTo($this->supervisor, TeamTicketNotification::class);
    }

    public function test_approvers_are_reminded_once_a_day(): void
    {
        $this->open('Yetki');
        Notification::fake();

        $this->assertSame(0, $this->approvals()->remind());
        $this->travel(25)->hours();
        $this->assertSame(1, $this->approvals()->remind());
        $this->assertSame(0, $this->approvals()->remind());
        Notification::assertSentTo($this->chief, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ApprovalReminder);
    }

    public function test_the_approver_sees_it_in_their_tab_and_may_add_notes(): void
    {
        $ticket = $this->open('Yetki');
        $rules = app(TicketActionRules::class);

        $this->assertSame([$ticket->id], TicketListTabs::query($this->chief, 'approvals')->pluck('id')->all());
        $this->assertTrue($rules->allows(TicketActionRules::APPROVE, $ticket, $this->chief));
        $this->assertTrue($rules->allows(TicketActionRules::COMMENT, $ticket, $this->chief));
        $this->assertFalse($rules->allows(TicketActionRules::COMMENT, $ticket, $this->supervisor));
    }

    // ── Screens ─────────────────────────────────────────────────────────

    public function test_the_form_names_the_approvers_and_offers_an_approval_where_none_is_needed(): void
    {
        $this->actingAs($this->requester);

        Livewire::test(CreateTeamTicket::class)
            ->fillForm(['ticket_type_id' => $this->type->id])
            ->fillForm(['team_id' => $this->team->id, 'custom_fields' => ['topic' => 'Donanım']])
            ->assertFormFieldIsVisible('request_approval')
            ->assertDontSee(__('ui.approval_preview_intro'))
            ->fillForm(['custom_fields' => ['topic' => 'Lisans']])
            ->assertFormFieldIsHidden('request_approval')
            ->assertSee([__('ui.approval_preview_intro'), 'AYŞE ŞEF', 'MEHMET DİREKTÖR'])
            ->fillForm(['title' => 'Test konusu', 'description' => 'Lisans gerekiyor, teşekkürler.'])
            ->call('create')
            ->assertSee(__('ui.request_confirm_note_approval'))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, Ticket::query()->sole()->status);
    }

    public function test_the_approver_decides_on_the_request_page(): void
    {
        $ticket = $this->open('Yetki');
        $this->actingAs($this->chief);

        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertSee([__('ui.approval_section'), __('ui.approval_status_pending'), 'AYŞE ŞEF', __('ui.summary_owner_approval')])
            ->assertActionVisible('approve')
            ->assertActionVisible('declineApproval')
            ->assertActionHidden('cancel')
            ->callAction('approve', ['note' => 'Uygun', 'escalate' => true])
            ->assertHasNoActionErrors();

        $this->assertSame(2, $ticket->fresh()->approval_levels);
        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, $ticket->fresh()->status);
    }

    public function test_the_type_screen_sets_approval_by_topic(): void
    {
        $admin = User::factory()->create(['username' => 'yonetici']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        Livewire::test(EditTicketType::class, ['record' => $this->type->id])
            ->assertFormFieldExists('approval_levels')
            ->fillForm(['approval_levels' => 1])
            ->call('save')
            ->assertHasNoFormErrors();

        $type = $this->type->fresh();
        $this->assertSame(1, $type->approval_levels);
        $this->assertSame(1, $type->approvalLevelsFor(['topic' => 'Donanım']));
        $this->assertSame(2, $type->approvalLevelsFor(['topic' => 'Lisans']));
    }

    public function test_the_steps_offered_follow_who_decides(): void
    {
        $ticket = $this->open('Yetki');

        $rules = app(TicketActionRules::class);
        $this->assertContains(TicketActionRules::APPROVE, $rules->available($ticket, $this->chief));
        $this->assertContains(TicketActionRules::DECLINE_APPROVAL, $rules->available($ticket, $this->chief));
        $this->assertNotContains(TicketActionRules::APPROVE, $rules->available($ticket, $this->requester));
    }

    public function test_the_only_administrator_opening_one_is_never_left_without_an_approver(): void
    {
        $admin = User::factory()->create(['username' => config('app.admin.username')]);
        $admin->assignRole('super_admin');
        User::query()->whereKeyNot($admin->id)->get()->each(fn (User $user) => $user->removeRole('super_admin'));
        $this->actingAs($admin);

        $ticket = app(TicketWorkflowService::class)->open($admin, $this->team, TaskPriorityEnum::Medium, 'Yetki lazım.', ['topic' => 'Yetki']);

        $this->assertSame(TicketApproval::SOURCE_ADMIN, TicketApproval::query()->sole()->source);
        $this->assertNotNull($this->approvals()->decision($ticket, $admin));
        $this->assertSame(TaskStatusEnum::OPEN, $this->approvals()->approve($ticket, $admin)->status);
    }

    public function test_a_manager_who_cannot_sign_in_is_skipped_for_the_fallback_approver(): void
    {
        $unit = $this->unit('SAHA', $this->top);
        Employee::factory()->create(['name' => 'HESAPSIZ ŞEF', 'email' => 'hesapsiz.sef@gmail.com', 'keycloak_sub' => null, 'status' => ActiveStatusEnum::ACTIVE, 'organization_assignments' => [
            ['organizationNodeId' => $unit->node_id, 'isManager' => true, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);
        $worker = $this->account($unit, 'SAHA ÇALIŞANI');
        $fallback = $this->account($this->top, 'İK UZMANI');
        $fallback->givePermissionTo(ApprovalService::PERMISSION_FALLBACK);
        $this->actingAs($worker);

        $ticket = app(TicketWorkflowService::class)->open($worker, $this->team, TaskPriorityEnum::Medium, 'Yetki lazım.', ['topic' => 'Yetki']);

        $this->assertSame(TicketApproval::SOURCE_FALLBACK, TicketApproval::query()->sole()->source);
        $this->assertNotNull($this->approvals()->decision($ticket, $fallback));
    }

    public function test_a_manager_with_a_gys_account_but_no_panel_account_yet_still_approves(): void
    {
        $unit = $this->unit('SAHA', $this->top);
        Employee::factory()->create(['name' => 'YENİ ŞEF', 'email' => Str::uuid().'@'.CompanyEmail::domains()[0], 'keycloak_sub' => (string) Str::uuid(), 'status' => ActiveStatusEnum::ACTIVE, 'organization_assignments' => [
            ['organizationNodeId' => $unit->node_id, 'isManager' => true, 'startDate' => '2020-01-01', 'endDate' => ''],
        ]]);
        $worker = $this->account($unit, 'SAHA ÇALIŞANI');
        $this->actingAs($worker);

        app(TicketWorkflowService::class)->open($worker, $this->team, TaskPriorityEnum::Medium, 'Yetki lazım.', ['topic' => 'Yetki']);

        $this->assertSame(TicketApproval::SOURCE_HR, TicketApproval::query()->sole()->source);
        $this->assertSame(['YENİ ŞEF'], TicketApproval::query()->sole()->candidates()->with('employee')->get()->pluck('employee.name')->all());
    }

    public function test_an_approver_who_left_hands_the_level_on(): void
    {
        $ticket = $this->open('Yetki');
        $this->assertSame(0, $this->approvals()->refreshStuck());

        // The chief leaves: HR ends the job, the next one up decides.
        $this->chief->employee->update(['status' => ActiveStatusEnum::INACTIVE]);
        Notification::fake();

        $this->assertSame(1, $this->approvals()->refreshStuck());
        $this->assertNotNull($this->approvals()->decision($ticket->fresh(), $this->director));
        Notification::assertSentTo($this->director, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ApprovalRequested);
    }

    // ── Yönetici müdahalesi ─────────────────────────────────────────────

    public function test_an_administrator_decides_for_an_unreachable_approver_with_a_reason(): void
    {
        $admin = $this->account($this->top, 'BT YÖNETİCİSİ');
        $admin->givePermissionTo(ApprovalService::PERMISSION_OVERRIDE);
        $ticket = $this->open('Yetki');
        $rules = app(TicketActionRules::class);

        $this->assertTrue($rules->allows(TicketActionRules::OVERRIDE_APPROVAL, $ticket, $admin));
        $this->assertFalse($rules->allows(TicketActionRules::OVERRIDE_APPROVAL, $ticket, $this->supervisor));
        // The approver decides the normal way.
        $this->assertFalse($rules->allows(TicketActionRules::OVERRIDE_APPROVAL, $ticket, $this->chief));

        try {
            $this->approvals()->approve($ticket, $admin, ' ', override: true);
            $this->fail('A reason is required.');
        } catch (TicketWorkflowException) {
        }

        $this->actingAs($admin);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertActionVisible('overrideApproval')
            ->callAction('overrideApproval', ['decision' => 'approve', 'reason' => 'Ayşe Hanım izinde, telefonla onay verdi.'])
            ->assertHasNoActionErrors();

        $approval = TicketApproval::query()->sole();
        $this->assertTrue($approval->overridden);
        $this->assertSame($admin->id, $approval->decided_by);
        $this->assertSame(TaskStatusEnum::OPEN, $ticket->fresh()->status);
        Notification::assertSentTo($this->chief, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ApprovalOverridden);

        $this->actingAs($this->requester);
        Livewire::test(ViewTeamTicket::class, ['record' => $ticket->id])
            ->assertSee(__('ui.approval_overridden'));
    }

    public function test_an_override_declines_too_and_nobody_overrides_their_own_request(): void
    {
        $admin = $this->account($this->top, 'BT YÖNETİCİSİ');
        $admin->givePermissionTo(ApprovalService::PERMISSION_OVERRIDE);

        $ticket = $this->approvals()->decline($this->open('Yetki'), $admin, 'Mükerrer talep.', override: true);
        $this->assertSame(TaskStatusEnum::REJECTED, $ticket->status);
        $this->assertTrue(TicketApproval::query()->sole()->overridden);

        $this->actingAs($admin);
        $own = app(TicketWorkflowService::class)->open($admin, $this->team, TaskPriorityEnum::Medium, 'Kendi talebim.', ['topic' => 'Yetki']);
        $this->assertFalse($this->approvals()->mayOverride($own, $admin));
    }

    public function test_an_override_answers_for_one_level_only(): void
    {
        $admin = $this->account($this->top, 'BT YÖNETİCİSİ');
        $admin->givePermissionTo(ApprovalService::PERMISSION_OVERRIDE);

        $ticket = $this->approvals()->approve($this->open('Lisans'), $admin, 'İzinde.', override: true);

        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL, $ticket->status);
        $this->assertNotNull($this->approvals()->decision($ticket, $this->director));
    }

    public function test_an_app_not_updated_never_meets_the_approval_status(): void
    {
        $ticket = $this->open('Yetki');
        $request = Request::create('/api/v1/tickets/'.$ticket->id);
        $request->setUserResolver(fn () => $this->requester);

        $old = (new TicketListResource($ticket))->toArray($request);
        $this->assertSame(['value' => TaskStatusEnum::OPEN->value, 'label' => TaskStatusEnum::PENDING_APPROVAL->getLabel()], $old['status']);

        $request->headers->set('X-Client-Features', 'steps-v2');
        $new = (new TicketListResource($ticket))->toArray($request);
        $this->assertSame(TaskStatusEnum::PENDING_APPROVAL->value, $new['status']['value']);
    }

    public function test_managers_who_lead_no_team_can_be_chosen_to_lend_their_approval(): void
    {
        $this->app->forgetScopedInstances();
        $grantors = app(DelegationService::class)->possibleGrantors()->pluck('name')->all();

        // MEHMET DİREKTÖR and AYŞE ŞEF manage HR units but lead no team.
        $this->assertContains('MEHMET DİREKTÖR', $grantors);
        $this->assertContains('AYŞE ŞEF', $grantors);
        $this->assertNotContains('ALİ PERSONEL', $grantors);
        $this->assertSame([DelegationService::APPROVE_REQUESTS], app(DelegationService::class)->grantableRights($this->director->employee));
    }
}

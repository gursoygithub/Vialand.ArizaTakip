<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\ExemptionReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\DelegationResource;
use App\Filament\Resources\DelegationResource\Pages\ManageDelegations;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Models\Delegation;
use App\Models\Employee;
use App\Models\HoldReason;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAssignment;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Notifications\TeamTicketNotification;
use App\Services\DelegationService;
use App\Services\SlaExemptionService;
use App\Services\TeamPerformanceService;
use App\Services\TeamTicketNotifier;
use App\Services\TicketActionRules;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Vekalet: a supervisor (or an approver) hands chosen rights on chosen teams
 * to somebody for a while; every check asks DelegationService.
 */
class DelegationTest extends TestCase
{
    use RefreshDatabase;

    private TicketWorkflowService $workflow;

    private DelegationService $delegations;

    private Team $team;

    private Team $otherTeam;

    private User $requester;

    private User $supervisor;

    private User $delegate;

    private Employee $delegateEmployee;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);

        $this->requester = $this->person()[1];
        [$supervisorEmployee, $this->supervisor] = $this->person();
        [$this->delegateEmployee, $this->delegate] = $this->person();
        [$techEmployee, $this->tech] = $this->person();
        $this->supervisor->givePermissionTo(DelegationService::PERMISSION_GRANT);

        $this->team = Team::factory()->create(['name' => 'Elektrik', 'supervisor_employee_id' => $supervisorEmployee->id]);
        $this->team->members()->attach($techEmployee->id);
        $this->otherTeam = Team::factory()->create(['name' => 'Mekanik', 'supervisor_employee_id' => $supervisorEmployee->id]);
        $this->workflow = app(TicketWorkflowService::class);
        $this->delegations = app(DelegationService::class);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(): array
    {
        $email = fake()->unique()->safeEmail();
        $user = User::factory()->create(['email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);

        return [Employee::factory()->create(['email' => $email, 'status' => ActiveStatusEnum::ACTIVE]), $user];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function give(array $data = [], ?User $grantor = null): Delegation
    {
        return $this->delegations->grant($grantor ?? $this->supervisor, array_merge([
            'delegate_employee_id' => $this->delegateEmployee->id,
            'rights' => [DelegationService::ASSIGN],
            'team_ids' => [$this->team->id],
        ], $data));
    }

    /**
     * Checks are cached per request; a new "request" sees changes.
     */
    private function fresh(): void
    {
        $this->app->forgetScopedInstances();
        $this->delegations = app(DelegationService::class);
    }

    private function open(?Team $team = null): Ticket
    {
        return $this->workflow->open($this->requester, $team ?? $this->team, TaskPriorityEnum::Urgent, 'Arıza.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertRefused(array $data, string $field, ?User $grantor = null): void
    {
        try {
            $this->give($data, $grantor);
            $this->fail('Delegation should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    // ── Giving ──────────────────────────────────────────────────────────

    public function test_only_what_the_grantor_has_can_be_given(): void
    {
        $this->assertRefused(['rights' => [DelegationService::APPROVE_EXEMPTION]], 'rights');
        $this->assertRefused(['team_ids' => [Team::factory()->create()->id]], 'team_ids');
        $this->assertRefused(['team_ids' => []], 'team_ids');
        $this->assertRefused(['rights' => []], 'rights');
        $this->assertRefused(['delegate_employee_id' => $this->supervisor->employee->id], 'delegate_employee_id');
        $this->assertRefused(['ends_at' => '2026-12-14 09:00'], 'ends_at');
        $this->assertSame(0, Delegation::count());
    }

    public function test_the_permission_is_needed_and_the_limit_holds(): void
    {
        $this->supervisor->revokePermissionTo(DelegationService::PERMISSION_GRANT);
        $this->assertRefused([], 'rights');
        $this->assertFalse($this->delegations->canGrant($this->supervisor));

        $this->supervisor->givePermissionTo(DelegationService::PERMISSION_GRANT);
        $this->give();
        $this->give(['starts_at' => '2026-12-20 09:00']);
        $this->assertRefused([], 'delegate_employee_id');
    }

    public function test_what_was_delegated_cannot_be_delegated_again(): void
    {
        $this->give(['rights' => DelegationService::TEAM_RIGHTS]);
        $this->delegate->givePermissionTo(DelegationService::PERMISSION_GRANT);
        $this->fresh();

        $this->assertSame([], $this->delegations->grantableRights($this->delegate->employee));
        $this->assertFalse($this->delegations->canGrant($this->delegate));
    }

    // ── Acting ──────────────────────────────────────────────────────────

    public function test_a_delegate_acts_only_with_the_given_rights_on_the_given_teams(): void
    {
        $this->give();
        $this->fresh();
        $ticket = $this->open();
        $rules = app(TicketActionRules::class);

        $this->assertContains(TicketActionRules::ASSIGN, $rules->available($ticket, $this->delegate));
        $this->assertNotContains(TicketActionRules::TRANSFER, $rules->available($ticket, $this->delegate));
        $this->assertNotContains(TicketActionRules::REJECT, $rules->available($ticket, $this->delegate));
        $this->assertSame([], $rules->available($this->open($this->otherTeam), $this->delegate));

        $ticket = $this->workflow->assign($ticket, $this->tech->employee, $this->delegate);
        $this->assertSame($this->tech->employee->id, $ticket->employee_id);

        $history = $ticket->statusHistories()->latest('id')->first();
        $this->assertSame($this->supervisor->employee->id, $history->on_behalf_of_employee_id);
        $this->assertStringContainsString('adına', (string) $history->byLabel());

        $this->expectException(TicketWorkflowException::class);
        $this->workflow->transfer($ticket, $this->otherTeam, $this->delegate, 'Yanlış ekip');
    }

    /**
     * @return array<int, bool> per row, oldest first: marked "… adına"?
     */
    private function marks(Ticket $ticket): array
    {
        return $ticket->statusHistories()->orderBy('id')->get()->map(fn (TicketStatusHistory $row): bool => $row->on_behalf_of_employee_id !== null)->all();
    }

    public function test_only_a_step_taken_with_a_delegated_right_is_in_the_supervisors_name(): void
    {
        // A member of the team who may also transfer for the supervisor.
        $this->team->members()->attach($this->delegateEmployee->id);
        $this->give(['rights' => [DelegationService::TRANSFER]]);
        $this->fresh();

        $ticket = $this->open();
        app(TicketCommentService::class)->addComment($ticket, $this->delegate, 'Bakıyorum');
        $ticket = $this->workflow->selfAssign($ticket, $this->delegate);
        $ticket = $this->workflow->release($ticket, $this->delegate, 'Yanlışlıkla aldım');
        $this->assertSame([], array_filter($this->marks($ticket)), 'all of it a member does anyway');

        $ticket = $this->workflow->transfer($ticket, $this->otherTeam, $this->delegate, 'Mekanik işi');
        $row = $ticket->statusHistories()->latest('id')->first();
        $this->assertSame($this->supervisor->employee->id, $row->on_behalf_of_employee_id);

        // Their own request on the same team is theirs too.
        $own = $this->workflow->open($this->delegate, $this->team, TaskPriorityEnum::Urgent, 'Benim arızam.');
        $own = $this->workflow->cancel($own, $this->delegate, 'Vazgeçtim');
        $this->assertSame([false, false], $this->marks($own));
    }

    public function test_each_delegated_step_is_marked_and_the_supervisors_own_is_not(): void
    {
        $this->give(['rights' => DelegationService::REQUEST_RIGHTS]);
        $this->fresh();
        $last = fn (Ticket $ticket): bool => collect($this->marks($ticket))->last();

        $ticket = $this->workflow->assign($this->open(), $this->tech->employee, $this->delegate);
        $this->assertTrue($last($ticket));
        $ticket = $this->workflow->startWork($ticket, $this->tech);
        $ticket = $this->workflow->hold($ticket, $this->tech, HoldReason::query()->firstOrFail(), 'Parça bekleniyor');
        $this->assertFalse($last($ticket));
        $ticket = $this->workflow->resume($ticket, $this->delegate);
        $this->assertTrue($last($ticket));
        $ticket = $this->workflow->release($ticket, $this->delegate, 'İzinli');
        $this->assertTrue($last($ticket));
        $this->assertTrue($last($this->workflow->cancel($ticket, $this->delegate, 'Gerek kalmadı')));
        $this->assertTrue($last($this->workflow->reject($this->open(), $this->delegate, RejectionReasonEnum::cases()[0])));

        $this->assertFalse($last($this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor)));
    }

    public function test_the_request_page_says_what_the_delegate_may_do(): void
    {
        $this->give(['rights' => [DelegationService::TRANSFER]]);
        $this->give(['rights' => [DelegationService::CANCEL, DelegationService::VIEW_REPORT]]);
        $this->fresh();
        $ticket = $this->open();
        $this->requester->assignRole('default');
        $page = fn () => Livewire::actingAs($this->requester)->test(ViewTeamTicket::class, ['record' => $ticket->id]);

        $page()->assertSee("Vekil: {$this->delegateEmployee->name} (Başka ekibe aktarma, İptal etme)");

        Delegation::query()->first()->update(['rights' => DelegationService::REQUEST_RIGHTS]);
        $this->fresh();
        $page()->assertSee("Vekil: {$this->delegateEmployee->name} (tüm talep işlemleri)");
    }

    public function test_wrong_marks_of_the_past_are_cleared_and_right_ones_stay(): void
    {
        $this->team->members()->attach($this->delegateEmployee->id);
        $this->give();
        $this->fresh();
        $ticket = $this->open();
        app(TicketCommentService::class)->addComment($ticket, $this->delegate, 'Not');
        $ticket = $this->workflow->selfAssign($ticket, $this->delegate);
        $ticket = $this->workflow->release($ticket, $this->delegate, 'Bıraktım');
        $this->travel(1)->hours();
        $ticket = $this->workflow->assign($ticket, $this->tech->employee, $this->delegate);
        $this->travel(1)->hours();
        $ticket = $this->workflow->release($ticket, $this->delegate, 'İzinli');
        $right = $this->marks($ticket);

        // As it was recorded before: everything of theirs.
        TicketStatusHistory::query()->where('changed_by', $this->delegate->id)->update(['on_behalf_of_employee_id' => $this->supervisor->employee->id]);
        (require database_path('migrations/2026_12_28_170000_clear_wrong_on_behalf_of_on_histories.php'))->up();

        $this->assertSame([false, false, false, false, false, true, true], $right);
        $this->assertSame($right, $this->marks($ticket));
    }

    public function test_rights_end_with_the_delegation_or_with_the_grantors_own_rights(): void
    {
        $delegation = $this->give(['ends_at' => '2026-12-16 09:00']);
        $this->fresh();
        $this->assertTrue($this->delegations->may($this->delegate, $this->team, DelegationService::ASSIGN));

        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00'));
        $this->fresh();
        $this->assertFalse($this->delegations->may($this->delegate, $this->team, DelegationService::ASSIGN));

        $delegation->update(['ends_at' => null]);
        $this->fresh();
        $this->assertTrue($this->delegations->may($this->delegate, $this->team, DelegationService::ASSIGN));

        // A new supervisor does not inherit the old one's delegates.
        $this->team->update(['supervisor_employee_id' => $this->tech->employee->id]);
        $this->fresh();
        $this->assertFalse($this->delegations->may($this->delegate, $this->team->fresh(), DelegationService::ASSIGN));
    }

    public function test_revoking_ends_it_at_once(): void
    {
        $delegation = $this->give();
        $this->delegations->revoke($delegation, $this->supervisor);
        $this->fresh();

        $this->assertSame('revoked', $delegation->fresh()->state());
        $this->assertFalse($this->delegations->may($this->delegate, $this->team, DelegationService::ASSIGN));
        $this->assertFalse($this->delegations->canRevoke($delegation->fresh(), $this->supervisor));
    }

    public function test_a_report_only_delegate_sees_the_report_but_not_the_requests(): void
    {
        $this->give(['rights' => [DelegationService::VIEW_REPORT]]);
        $this->fresh();
        $ticket = $this->open();

        $this->assertSame(['Elektrik'], app(TeamPerformanceService::class)->teamsVisibleTo($this->delegate)->pluck('name')->all());
        $this->assertFalse(Ticket::query()->visibleInTeamWorkflow($this->delegate)->whereKey($ticket->id)->exists());
        $this->assertSame([], app(TicketActionRules::class)->available($ticket, $this->delegate));
    }

    public function test_a_request_delegate_sees_and_follows_the_teams_requests(): void
    {
        $this->give();
        $this->fresh();
        $ticket = $this->open();

        $this->assertTrue(Ticket::query()->visibleInTeamWorkflow($this->delegate)->whereKey($ticket->id)->exists());
        $this->assertContains(TicketActionRules::COMMENT, app(TicketActionRules::class)->available($ticket, $this->delegate));
    }

    // ── Notices ─────────────────────────────────────────────────────────

    public function test_supervisor_notices_follow_the_chosen_mode(): void
    {
        $opened = fn (User $user): bool => Notification::sent($user, TeamTicketNotification::class)
            ->contains(fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::Opened);

        $this->open();
        $this->assertTrue($opened($this->supervisor));
        $this->assertFalse($opened($this->delegate));

        $delegation = $this->give(['notify_mode' => DelegationService::NOTIFY_DELEGATE]);
        $this->fresh();
        Notification::fake();
        $this->open();
        $this->assertFalse($opened($this->supervisor));
        $this->assertTrue($opened($this->delegate));

        $this->delegations->revoke($delegation, $this->supervisor);
        $this->give(['notify_mode' => DelegationService::NOTIFY_BOTH]);
        $this->fresh();
        Notification::fake();
        $this->open();
        $this->assertTrue($opened($this->supervisor));
        $this->assertTrue($opened($this->delegate));
    }

    public function test_a_breach_reaches_the_supervisor_even_with_delegate_only_notices(): void
    {
        $this->give(['notify_mode' => DelegationService::NOTIFY_DELEGATE]);
        $this->fresh();
        $ticket = $this->open();
        Notification::fake();

        app(TeamTicketNotifier::class)->dispatch(TeamTicketEventEnum::SlaBreached, $ticket, null);

        foreach ([$this->supervisor, $this->delegate] as $user) {
            Notification::assertSentTo($user, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::SlaBreached);
        }
    }

    public function test_assignees_who_never_signed_in_are_marked(): void
    {
        $fieldWorker = Employee::factory()->create(['name' => 'SAHA PERSONELI', 'status' => ActiveStatusEnum::ACTIVE, 'email' => '']);
        $this->team->members()->attach($fieldWorker->id);

        $labels = app(TicketActionRules::class)->assignableEmployees($this->open())
            ->mapWithKeys(fn (Employee $employee): array => [$employee->name => TicketActionRules::assigneeLabel($employee)]);

        $this->assertStringContainsString(__('ui.never_signed_in'), $labels['SAHA PERSONELI']);
        $this->assertStringNotContainsString(__('ui.never_signed_in'), $labels[$this->tech->employee->name]);
    }

    // ── Leave: handing work over ────────────────────────────────────────

    public function test_the_holder_gives_back_work_in_hand_but_leaves_paused_work_alone(): void
    {
        $working = $this->workflow->startWork($this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor), $this->tech);
        $held = $this->workflow->hold($this->workflow->startWork($this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor), $this->tech),
            $this->tech, 'awaiting_parts', 'Parça bekleniyor');
        Notification::fake();

        $result = $this->workflow->handOverAll($this->tech->employee, $this->tech, null, 'İzin');

        $this->assertSame([$working->ticket_no], $result['done']);
        $this->assertArrayHasKey($held->ticket_no, $result['skipped']);
        $this->assertSame(TaskStatusEnum::OPEN, $working->fresh()->status);
        $this->assertNull($working->fresh()->employee_id);
        $this->assertSame(TaskStatusEnum::ON_HOLD, $held->fresh()->status);
        $this->assertSame(TicketAssignment::END_RELEASED, $working->assignments()->latest('id')->first()->end_reason);
        $this->assertSame($this->tech->id, $working->statusHistories()->latest('id')->first()->changed_by);

        // One summary to the supervisor, not a notice per request.
        Notification::assertSentTo($this->supervisor, DatabaseNotification::class);
        Notification::assertNotSentTo($this->supervisor, TeamTicketNotification::class);
    }

    public function test_a_manager_hands_a_persons_work_to_a_member_and_skips_what_does_not_fit(): void
    {
        [$otherEmployee] = $this->person();
        $this->team->members()->attach($otherEmployee->id);
        $mine = $this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor);
        [$outsideSupervisor] = $this->person();
        $outside = Team::factory()->create(['supervisor_employee_id' => $outsideSupervisor->id]);
        $outside->members()->attach($this->tech->employee->id);
        $foreign = $this->workflow->assign($this->open($outside), $this->tech->employee, User::factory()->create()->assignRole('super_admin'));

        $result = $this->workflow->handOverAll($this->tech->employee, $this->supervisor, $otherEmployee, 'İzin');

        $this->assertSame([$mine->ticket_no], $result['done']);
        $this->assertSame($otherEmployee->id, $mine->fresh()->employee_id);
        $this->assertArrayHasKey($foreign->ticket_no, $result['skipped']);
        $this->assertSame($this->tech->employee->id, $foreign->fresh()->employee_id);
    }

    public function test_a_delegate_with_the_assign_right_hands_work_over_too(): void
    {
        $ticket = $this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor);
        $this->give();
        $this->fresh();

        $result = app(TicketWorkflowService::class)->handOverAll($this->tech->employee, $this->delegate, null, 'İzin');

        $this->assertSame([$ticket->ticket_no], $result['done']);
    }

    public function test_release_mine_on_the_list(): void
    {
        $ticket = $this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor);
        $this->tech->assignRole('default');
        $this->actingAs($this->tech);

        Livewire::test(ListTeamTickets::class)
            ->assertActionVisible('releaseMine')
            ->assertActionHidden('handOverAll')
            ->callAction('releaseMine', ['reason' => 'Yıllık izin']);

        $this->assertSame(TaskStatusEnum::OPEN, $ticket->fresh()->status);
    }

    // ── Exemption approval ──────────────────────────────────────────────

    public function test_an_approver_can_hand_over_the_approval_but_never_for_the_delegates_own_team(): void
    {
        [, $approver] = $this->person();
        $approver->givePermissionTo([SlaExemptionService::PERMISSION_APPROVE, DelegationService::PERMISSION_GRANT]);
        [$outsiderEmployee, $outsider] = $this->person();

        $ticket = $this->workflow->startWork($this->workflow->assign($this->open(), $this->tech->employee, $this->supervisor), $this->tech);
        $this->travel(150)->minutes();
        $ticket = $this->workflow->resolve($ticket, $this->tech);
        $exemptions = app(SlaExemptionService::class);
        $exemption = $exemptions->request($ticket->currentCycle, $this->tech, ExemptionReasonEnum::ExternalFactor, 'Elektrik kesintisi.');

        $this->delegations->grant($approver, ['delegate_employee_id' => $outsiderEmployee->id, 'rights' => [DelegationService::APPROVE_EXEMPTION], 'notify_mode' => DelegationService::NOTIFY_BOTH]);
        $this->fresh();
        $this->assertTrue($exemptions->canDecide($exemption, $outsider));
        $this->assertTrue(app(SlaExemptionService::class)->approversFor($exemption)->contains('id', $outsider->id));

        // The team's own delegate never decides on the team's breach.
        $this->give(['rights' => [DelegationService::ASSIGN]]);
        $this->delegations->grant($approver, ['delegate_employee_id' => $this->delegateEmployee->id, 'rights' => [DelegationService::APPROVE_EXEMPTION]]);
        $this->fresh();
        $this->assertFalse(app(SlaExemptionService::class)->canDecide($exemption, $this->delegate));
    }

    // ── For somebody else ───────────────────────────────────────────────

    public function test_a_manager_records_a_delegation_for_a_supervisor_who_never_logged_in(): void
    {
        $absent = Employee::factory()->create(['status' => ActiveStatusEnum::ACTIVE]);
        $team = Team::factory()->create(['name' => 'Peyzaj', 'supervisor_employee_id' => $absent->id]);
        $admin = User::factory()->create(['username' => 'yonetici']);
        $admin->assignRole('super_admin');

        $delegation = $this->delegations->grant($admin, [
            'grantor_employee_id' => $absent->id,
            'delegate_employee_id' => $this->delegateEmployee->id,
            'rights' => [DelegationService::ASSIGN],
            'team_ids' => [$team->id],
        ]);
        $this->fresh();

        $this->assertSame($admin->id, $delegation->created_by_user_id);
        $this->assertTrue($this->delegations->may($this->delegate, $team, DelegationService::ASSIGN));
        $this->assertFalse($this->delegations->may($this->delegate, $this->team, DelegationService::ASSIGN));
    }

    public function test_only_managers_record_for_somebody_else_and_only_what_that_person_has(): void
    {
        $this->assertRefused(['grantor_employee_id' => $this->tech->employee->id, 'team_ids' => []], 'rights');

        $admin = User::factory()->create(['username' => 'yonetici']);
        $admin->assignRole('super_admin');
        $this->assertRefused(['grantor_employee_id' => $this->tech->employee->id], 'rights', $admin);

        $this->give(['grantor_employee_id' => $this->supervisor->employee->id], $admin);
        Notification::assertSentTo($this->supervisor, DatabaseNotification::class);
    }

    // ── Screen ──────────────────────────────────────────────────────────

    public function test_supervisor_gives_a_delegation_on_the_screen(): void
    {
        $this->actingAs($this->supervisor);

        Livewire::test(ManageDelegations::class)
            ->callAction('create', [
                'delegate_employee_id' => $this->delegateEmployee->id,
                'rights' => [DelegationService::ASSIGN, DelegationService::TRANSFER],
                'team_ids' => [$this->team->id],
                'notify_mode' => DelegationService::NOTIFY_BOTH,
                'starts_at' => '2026-12-15 09:00',
            ])
            ->assertHasNoActionErrors();

        $delegation = Delegation::sole();
        $this->assertSame([DelegationService::ASSIGN, DelegationService::TRANSFER], $delegation->rights);
        $this->assertSame([$this->team->id], $delegation->teams->modelKeys());
    }

    public function test_with_the_permission_but_nothing_to_give_the_screen_says_why(): void
    {
        [, $user] = $this->person();
        $user->givePermissionTo(DelegationService::PERMISSION_GRANT);
        $this->actingAs($user);

        $this->assertTrue(DelegationResource::canViewAny());
        $this->assertFalse(DelegationResource::canCreate());
        Livewire::test(ManageDelegations::class)->assertSee(__('ui.delegation_nothing_to_give'));
    }

    public function test_without_the_permission_the_screen_offers_nothing_to_give(): void
    {
        $this->actingAs($this->tech);

        $this->assertFalse(DelegationResource::canViewAny());
        $this->assertFalse(DelegationResource::canCreate());
    }

    public function test_a_delegation_opens_only_the_steps_it_names(): void
    {
        $ticket = $this->open();
        $this->give(['rights' => [DelegationService::TRANSFER]]);
        $this->fresh();

        // A transfer delegation transfers; it does not change the CC list.
        $rules = app(TicketActionRules::class);
        $this->assertTrue($rules->allows(TicketActionRules::TRANSFER, $ticket, $this->delegate));
        $this->assertFalse($rules->allows(TicketActionRules::ADD_WATCHERS, $ticket, $this->delegate));
        $this->assertFalse($rules->allows(TicketActionRules::ASSIGN, $ticket, $this->delegate));

        // Not even "Atama ve devretme": the CC list is the supervisor's.
        $this->give(['rights' => [DelegationService::ASSIGN]]);
        $this->fresh();
        $this->assertTrue(app(TicketActionRules::class)->allows(TicketActionRules::ASSIGN, $ticket, $this->delegate));
        $this->assertFalse(app(TicketActionRules::class)->allows(TicketActionRules::ADD_WATCHERS, $ticket, $this->delegate));
    }
}

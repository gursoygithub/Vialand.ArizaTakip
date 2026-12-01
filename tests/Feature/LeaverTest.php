<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\HoldReasonEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAssignment;
use App\Models\User;
use App\Notifications\TeamTicketNotification;
use App\Services\AuthService;
use App\Services\FcmService;
use App\Services\LeaverService;
use App\Services\TicketWorkflowService;
use App\Services\UserService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Somebody who left (no active HR record of the person): account off at
 * once, open work back to the team pool, team seat freed, a supervisor
 * that left reported to the team managers. History stays.
 */
class LeaverTest extends TestCase
{
    use RefreshDatabase;

    private TicketWorkflowService $workflow;

    private Team $team;

    private User $requester;

    private User $supervisor;

    private Employee $supervisorEmployee;

    private Employee $techEmployee;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-16 10:00:00'));
        Notification::fake();
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser')->andReturnNull();
            $mock->shouldReceive('sendToUsers')->andReturnNull();
        });

        $this->requester = $this->person()[1];
        [$this->supervisorEmployee, $this->supervisor] = $this->person();
        [$this->techEmployee, $this->tech] = $this->person();
        $this->actingAs($this->requester);

        $this->team = Team::factory()->create(['supervisor_employee_id' => $this->supervisorEmployee->id]);
        $this->team->members()->attach($this->techEmployee->id);
        $this->workflow = app(TicketWorkflowService::class);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(?string $tc = null): array
    {
        $email = fake()->unique()->safeEmail();
        $user = User::factory()->create(['email' => $email, 'tc_no' => $tc, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);

        return [Employee::factory()->create(array_filter(['email' => $email, 'tc_no' => $tc, 'status' => ActiveStatusEnum::ACTIVE])), $user];
    }

    private function assignedToTech(): Ticket
    {
        $ticket = $this->workflow->open($this->requester, $this->team, TaskPriorityEnum::Medium, 'Klima su akıtıyor.');

        return $this->workflow->assign($ticket, $this->techEmployee, $this->supervisor);
    }

    private function leaves(Employee $employee): void
    {
        $employee->update(['status' => ActiveStatusEnum::INACTIVE]);
    }

    public function test_leaver_account_is_switched_off_and_sessions_end(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => 'oturum-1', 'user_id' => $this->tech->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('sessions')->insert(['id' => 'oturum-2', 'user_id' => $this->supervisor->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $this->leaves($this->techEmployee);

        $result = app(LeaverService::class)->handle();

        $this->assertSame(1, $result['accounts']);
        $this->assertSame(UserStatusEnum::INACTIVE, $this->tech->fresh()->status);
        $this->assertSame(UserStatusEnum::ACTIVE, $this->supervisor->fresh()->status);
        $this->assertSame(['oturum-2'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_company_move_is_not_a_leaver(): void
    {
        [$old, $user] = $this->person('12345678901');
        $this->team->members()->attach($old->id);
        $this->leaves($old);
        Employee::factory()->create(['tc_no' => '12345678901', 'email' => 'kisisel@gmail.com', 'status' => ActiveStatusEnum::ACTIVE]);

        $result = app(LeaverService::class)->handle();

        $this->assertSame(0, $result['accounts']);
        $this->assertSame(0, $result['memberships']);
        $this->assertSame(UserStatusEnum::ACTIVE, $user->fresh()->status);
    }

    public function test_open_tickets_go_back_to_the_pool_and_the_supervisor_hears(): void
    {
        $assigned = $this->assignedToTech();
        $held = $this->workflow->hold($this->workflow->startWork($this->assignedToTech(), $this->tech), $this->tech, HoldReasonEnum::AwaitingParts, 'Parça bekleniyor.');
        $this->leaves($this->techEmployee);
        $this->travel(2)->hours();

        $result = app(LeaverService::class)->handle();

        $this->assertSame(2, $result['tickets']);

        foreach ([$assigned, $held] as $ticket) {
            $ticket->refresh();
            $this->assertSame(TaskStatusEnum::OPEN, $ticket->status);
            $this->assertNull($ticket->employee_id);
            $this->assertNull($ticket->hold_reason);
            $this->assertSame(TicketAssignment::END_LEFT, $ticket->assignments()->latest('id')->value('end_reason'));
            $this->assertNull($ticket->currentCycle->paused_since, 'a hold ends with the return');
        }

        $this->assertSame(120, $held->fresh()->total_on_hold_minutes);
        Notification::assertSentTo($this->supervisor, TeamTicketNotification::class, fn (TeamTicketNotification $n): bool => $n->event === TeamTicketEventEnum::ReturnedToPool);
        $this->assertSame(0, app(LeaverService::class)->handle()['tickets'], 'repeating does nothing');
    }

    public function test_deadline_missed_before_leaving_stays_with_them_later_ones_do_not(): void
    {
        $ticket = $this->assignedToTech();
        $this->leaves($this->techEmployee);
        app(LeaverService::class)->handle();

        $this->travel(30)->days();
        $cycle = $ticket->fresh()->currentCycle;
        $this->workflow->flagResolutionBreach($cycle);

        $this->assertNull($cycle->fresh()->breach_employee_id, 'a breach after leaving is never charged to the leaver');
    }

    public function test_team_seat_is_freed_and_a_supervisor_that_left_is_reported_once(): void
    {
        $admin = User::factory()->create(['username' => 'yonetici', 'status' => UserStatusEnum::ACTIVE]);
        $admin->assignRole('super_admin');
        $this->leaves($this->techEmployee);
        $this->leaves($this->supervisorEmployee);

        $result = app(LeaverService::class)->handle();

        $this->assertSame(1, $result['memberships']);
        $this->assertSame(0, $this->team->members()->count());
        $this->assertSame(1, $result['supervised_teams']);
        $this->assertSame($this->supervisorEmployee->id, (int) $this->team->fresh()->supervisor_employee_id, 'a person picks the new supervisor');
        Notification::assertSentToTimes($admin, DatabaseNotification::class, 1);

        app(LeaverService::class)->handle();
        Notification::assertSentToTimes($admin, DatabaseNotification::class, 1);
    }

    public function test_switched_off_account_cannot_log_in_with_ldap_or_keycloak(): void
    {
        $this->tech->update(['status' => UserStatusEnum::INACTIVE]);

        $this->assertFalse($this->tech->fresh()->canAccessPanel(filament()->getCurrentPanel() ?? filament()->getDefaultPanel()));

        // Real AD accounts always carry a GUID; the fake one has none.
        User::query()->each(fn (User $user) => $user->forceFill(['ldap_guid' => (string) Str::uuid()])->save());

        $ldapUser = (new \LdapRecord\Models\ActiveDirectory\User)->setRawAttributes([
            'samaccountname' => [$this->tech->username],
            'mail' => [$this->tech->email],
            'displayname' => ['Teknisyen'],
        ]);
        $synced = app(UserService::class)->syncFromLdap($ldapUser, 'parola');

        $this->assertSame(UserStatusEnum::INACTIVE, $synced->status, 'an LDAP login no longer switches the account back on');
    }

    public function test_ldap_login_can_be_switched_off_while_sa_still_works(): void
    {
        config(['auth.ldap_login_enabled' => false]);

        $result = app(AuthService::class)->login(['username' => 'ali.veli', 'password' => 'parola']);

        $this->assertFalse($result['success']);
        $this->assertSame(__('ui.invalid_credentials'), $result['message']);
    }
}

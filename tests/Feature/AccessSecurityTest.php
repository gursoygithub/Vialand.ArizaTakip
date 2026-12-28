<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Http\Middleware\EnsureAccountOpen;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\Team;
use App\Models\User;
use App\Services\AccountAccess;
use App\Services\KeycloakLoginService;
use App\Services\LeaverService;
use App\Services\PersonnelEventHandler;
use App\Services\RoleGrants;
use App\Services\TeamTicketNotifier;
use App\Services\TicketWorkflowService;
use Database\Seeders\PermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The red line: somebody who left has no way in and no open session, nobody
 * gives themselves (or others) more rights than they have, and nothing of
 * ours can be opened without a sign-in.
 */
class AccessSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const SUB = 'a1b2c3d4-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Notification::fake();
        config(['session.driver' => 'database', 'app.admin.username' => 'sa', 'app.admin.email' => 'sa@example.com']);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
    }

    /**
     * @param  array<string, mixed>  $person
     * @param  array<string, mixed>  $account
     * @return array{0: Employee, 1: User}
     */
    private function person(array $person = [], array $account = []): array
    {
        $email = fake()->unique()->userName().'@example.com';
        $employee = Employee::factory()->create(['email' => $email, 'status' => ActiveStatusEnum::ACTIVE, ...$person]);
        $user = User::factory()->create(['email' => $email, 'name' => $employee->name, 'username' => 'u'.fake()->unique()->numerify('######'), 'status' => UserStatusEnum::ACTIVE, 'tc_no' => null]);
        $user->forceFill($account)->save();
        $user->assignRole('default');

        return [$employee, $user];
    }

    private function keycloak(string $sub, string $username, string $email, string $name): array
    {
        return app(KeycloakLoginService::class)->login((new SocialiteUser)
            ->setRaw(['sub' => $sub])
            ->map(['id' => $sub, 'nickname' => $username, 'name' => $name, 'email' => $email]));
    }

    private function holderOf(string ...$permissions): User
    {
        [, $user] = $this->person();
        $user->givePermissionTo(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        return $user;
    }

    // ── Somebody who left ───────────────────────────────────────────────

    public function test_open_session_ends_on_the_very_next_request(): void
    {
        [$employee, $user] = $this->person();
        $this->actingAs($user)->get('/')->assertOk();

        // Only HR's record changed; no job has run.
        $employee->update(['status' => ActiveStatusEnum::INACTIVE]);

        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(UserStatusEnum::INACTIVE, $user->fresh()->status, 'closed there and then');
        $this->get('/')->assertRedirect();
    }

    public function test_background_request_of_an_open_page_is_refused_too(): void
    {
        [$employee, $user] = $this->person();
        $employee->update(['status' => ActiveStatusEnum::INACTIVE]);

        $this->actingAs($user)->withHeader('X-Livewire', '1')->post(app('livewire')->getUpdateUri(), [])->assertStatus(419);
        $this->assertGuest();
    }

    public function test_access_ends_at_midnight_after_the_last_working_day(): void
    {
        [, $user] = $this->person(['exit_date' => today()]);
        $access = app(AccountAccess::class);

        $this->assertTrue($access->mayEnter($user), 'the last day is still a working day');

        $this->travelTo(today()->addDay()->addSecond());
        $this->assertFalse($access->mayEnter($user));
    }

    /**
     * Each link alone must be enough to recognise the person.
     */
    public function test_leaver_is_recognised_by_every_link(): void
    {
        $access = app(AccountAccess::class);
        $gone = ['status' => ActiveStatusEnum::INACTIVE, 'email' => ''];

        foreach ([
            [['keycloak_sub' => self::SUB], ['keycloak_sub' => self::SUB]],
            [['tc_no' => '12345678901'], ['tc_no' => '12345678901']],
            [['employee_id' => 'ik-7'], ['employee_id' => 'ik-7']],
        ] as [$person, $account]) {
            [, $user] = $this->person([...$gone, ...$person], $account);
            $this->assertTrue($access->hasLeft($user), json_encode($account));
        }

        [$removed, $user] = $this->person();
        $removed->delete();
        $this->assertTrue($access->hasLeft($user), 'a record removed from HR');
    }

    public function test_address_handed_to_a_colleague_does_not_keep_the_old_account_open(): void
    {
        [$old, $user] = $this->person(['keycloak_sub' => self::SUB, 'tc_no' => '12345678901', 'name' => 'Ali Veli'], ['keycloak_sub' => self::SUB]);
        $email = $old->email;
        $old->update(['status' => ActiveStatusEnum::INACTIVE]);
        Employee::factory()->create(['email' => $email, 'tc_no' => '10987654321', 'name' => 'Ayşe Kaya', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->assertTrue(app(AccountAccess::class)->hasLeft($user));
    }

    public function test_company_change_does_not_lock_the_person_out(): void
    {
        [$old, $user] = $this->person(['tc_no' => null, 'name' => 'ALİ VELİ'], ['employee_id' => 'eski']);
        $old->update(['employee_id' => 'eski', 'status' => ActiveStatusEnum::INACTIVE]);
        Employee::factory()->create(['email' => $user->email, 'tc_no' => '10987654321', 'name' => 'Ali Can Veli', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->assertFalse(app(AccountAccess::class)->hasLeft($user));
    }

    public function test_leaver_without_an_account_cannot_open_one_through_keycloak(): void
    {
        Employee::factory()->create(['email' => 'ali.veli@example.com', 'name' => 'Ali Veli', 'status' => ActiveStatusEnum::INACTIVE]);

        $byEmail = $this->keycloak(self::SUB, 'ali.veli', 'ali.veli@example.com', 'Ali Veli');
        $byName = $this->keycloak('baska', 'aveli', 'aveli@example.com', 'ALI VELI');

        $this->assertFalse($byEmail['success']);
        $this->assertFalse($byName['success'], 'another address does not help either');
        $this->assertSame(__('ui.access_left'), $byName['message']);
        $this->assertSame(0, User::query()->count());
    }

    public function test_somebody_new_with_a_leavers_name_still_gets_in(): void
    {
        Employee::factory()->create(['name' => 'Ali Veli', 'email' => 'eski@example.com', 'status' => ActiveStatusEnum::INACTIVE]);
        Employee::factory()->create(['name' => 'Ali Veli', 'email' => '', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->assertTrue($this->keycloak(self::SUB, 'ali.veli', 'ali.veli@example.com', 'Ali Veli')['success']);
    }

    public function test_nobody_becomes_the_system_administrator_through_keycloak(): void
    {
        $this->assertFalse($this->keycloak(self::SUB, 'SA', 'x@example.com', 'Biri')['success']);
        $this->assertFalse($this->keycloak(self::SUB, 'biri', 'sa@example.com', 'Biri')['success']);
        $this->assertSame(0, User::withoutGlobalScopes()->count());
    }

    public function test_deleted_account_is_not_opened_again_by_signing_in(): void
    {
        [, $user] = $this->person([], ['username' => 'ali.veli', 'keycloak_sub' => self::SUB]);
        $user->delete();

        $this->assertFalse($this->keycloak(self::SUB, 'ali.veli', $user->email, $user->name)['success']);
        $this->assertSame(1, User::query()->withTrashed()->count());
    }

    public function test_hr_message_closes_the_account_its_sessions_and_devices_at_once(): void
    {
        config(['hr.kafka.tenant_id' => '11111111-1111-4111-8111-111111111111']);
        $personnelId = (string) Str::uuid();
        [$employee, $user] = $this->person(['personnel_id' => $personnelId, 'keycloak_sub' => self::SUB, 'email' => ''], ['keycloak_sub' => self::SUB]);
        DB::table('sessions')->insert(['id' => 'acik', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        FcmToken::upsertForUser($user->id, 'cihaz');

        // HR no longer names the Keycloak account of the leaver.
        app(PersonnelEventHandler::class)->handle(json_encode([
            'eventId' => (string) Str::uuid(), 'eventType' => PersonnelEventHandler::EVENT_TYPE, 'occurredAt' => now()->toIso8601String(),
            'tenantId' => '11111111-1111-4111-8111-111111111111',
            'data' => ['personnelId' => $personnelId, 'firstName' => 'Ali', 'lastName' => 'Veli', 'isActive' => false],
        ]));

        $this->assertSame(self::SUB, $employee->fresh()->keycloak_sub, 'still recognisable');
        $this->assertSame(UserStatusEnum::INACTIVE, $user->fresh()->status);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertFalse(FcmToken::query()->where('user_id', $user->id)->value('is_active'));
    }

    public function test_leaver_gets_no_notices_of_old_requests(): void
    {
        [, $supervisor] = $this->person();
        [$requesterEmployee, $requester] = $this->person();
        [$cc] = $this->person();
        $cc->user()->first()?->forceDelete();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisor->employee->id]);
        $this->actingAs($requester);
        $ticket = app(TicketWorkflowService::class)->open($requester, $team, TaskPriorityEnum::Medium, 'Klima su akıtıyor.');
        $ticket->watchers()->attach($cc->id, ['added_by' => $requester->id]);

        $requesterEmployee->update(['status' => ActiveStatusEnum::INACTIVE]);
        $cc->update(['status' => ActiveStatusEnum::INACTIVE]);
        Notification::fake();
        app(TeamTicketNotifier::class)->dispatch(TeamTicketEventEnum::Resolved, $ticket->fresh(), $supervisor);

        Notification::assertNothingSent();
    }

    public function test_returning_person_gets_in_again_but_not_with_the_old_rights(): void
    {
        [$employee, $user] = $this->person();
        $user->assignRole('super_admin');
        $leavers = app(LeaverService::class);

        // HR corrects itself the same day: nothing is lost.
        $employee->update(['status' => ActiveStatusEnum::INACTIVE]);
        $leavers->handle();
        $this->assertSame(UserStatusEnum::INACTIVE, $user->fresh()->status);
        $employee->update(['status' => ActiveStatusEnum::ACTIVE]);
        $this->assertSame(1, $leavers->handle()['reopened']);
        $this->assertTrue($user->fresh()->hasRole('super_admin'));

        // Hired again months later: a fresh start.
        $employee->update(['status' => ActiveStatusEnum::INACTIVE]);
        $leavers->handle();
        $this->travel(90)->days();
        $employee->update(['status' => ActiveStatusEnum::ACTIVE]);
        $leavers->handle();
        $this->assertSame(UserStatusEnum::ACTIVE, $user->fresh()->status);
        $this->assertSame(['default'], $user->fresh()->getRoleNames()->all());
    }

    // ── Sessions and closing by hand ────────────────────────────────────

    public function test_session_ends_after_its_longest_time_even_when_in_use(): void
    {
        [, $user] = $this->person();
        $this->actingAs($user)->withSession([EnsureAccountOpen::SIGNED_IN_AT => now()->subHours(13)->timestamp])
            ->get('/')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($user)->withSession([EnsureAccountOpen::SIGNED_IN_AT => now()->subHours(11)->timestamp])
            ->get('/')->assertOk();
    }

    public function test_only_an_administrator_closes_and_opens_access_and_never_for_a_leaver(): void
    {
        $this->person(); // id 1 is never listed
        [$employee, $user] = $this->person();
        $viewer = $this->holderOf('view_any_user', 'view_user', 'update_user', 'view_all_users');
        $this->actingAs($viewer);
        Livewire::test(ViewUser::class, ['record' => $user->id])->assertActionHidden('closeAccess');

        $viewer->assignRole('super_admin');
        $this->actingAs($viewer->fresh());
        Livewire::test(ViewUser::class, ['record' => $user->id])->callAction('closeAccess');
        $this->assertSame(UserStatusEnum::SUSPENDED, $user->fresh()->status);

        app(LeaverService::class)->handle();
        $this->assertSame(UserStatusEnum::SUSPENDED, $user->fresh()->status, 'HR does not undo an administrator');

        Livewire::test(ViewUser::class, ['record' => $user->id])->callAction('openAccess');
        $this->assertSame(UserStatusEnum::ACTIVE, $user->fresh()->status);

        $employee->update(['status' => ActiveStatusEnum::INACTIVE]);
        app(LeaverService::class)->handle();
        Livewire::test(ViewUser::class, ['record' => $user->id])->callAction('openAccess');
        $this->assertSame(UserStatusEnum::INACTIVE, $user->fresh()->status);
    }

    // ── Rights ──────────────────────────────────────────────────────────

    public function test_role_giver_cannot_give_or_take_more_than_they_have(): void
    {
        $giver = $this->holderOf('view_any_user', 'view_user', 'update_user', 'view_all_users', 'user.role.assign',
            'view_any_team::ticket', 'view_team::ticket', 'create_team::ticket');
        [, $person] = $this->person();
        $strong = Role::create(['name' => 'Güçlü'])->givePermissionTo('ticket.view.all');
        $admin = Role::findByName('super_admin');
        $default = Role::findByName('default');
        $grants = app(RoleGrants::class);

        $grants->sync($giver, $person, [$default->id, $strong->id, $admin->id]);
        $this->assertSame(['default'], $person->fresh()->getRoleNames()->all());

        $person->assignRole($admin);
        $grants->sync($giver, $person->fresh(), []);
        $this->assertSame(['super_admin'], $person->fresh()->getRoleNames()->all());

        $person->syncRoles([$default]);
        $this->actingAs($giver);
        rescue(fn () => Livewire::test(EditUser::class, ['record' => $person->id])->fillForm(['roles' => [$admin->id]])->call('save'), report: false);
        $this->assertFalse($person->fresh()->hasRole('super_admin'));

        $giver->assignRole($admin);
        $this->actingAs($giver->fresh());
        Livewire::test(EditUser::class, ['record' => $person->id])->fillForm(['roles' => [$default->id, $strong->id]])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($person->fresh()->hasRole('Güçlü'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'users', 'subject_id' => $person->id, 'causer_id' => $giver->id]);
    }

    public function test_role_editor_cannot_add_a_right_they_lack_or_touch_the_administrator_role(): void
    {
        $editor = $this->holderOf('view_any_role', 'view_role', 'create_role', 'update_role', 'delete_role', 'view_any_team::ticket');
        $role = Role::create(['name' => 'Rapor']);
        $admin = Role::findByName('super_admin');
        $this->actingAs($editor);

        $this->assertFalse($editor->can('update', $admin));
        $this->assertFalse($editor->can('delete', $admin));
        $this->get(route('filament.dashboard.resources.shield.roles.edit', $admin))->assertNotFound();

        Livewire::test(EditRole::class, ['record' => $role->id])->fillForm(['custom_permissions' => ['ticket.view.all']])->call('save');
        $this->assertCount(0, $role->fresh()->permissions);

        Livewire::test(CreateRole::class)->fillForm(['name' => 'Super_Admin', 'guard_name' => 'api'])->call('create');
        $this->assertSame(1, Role::query()->whereRaw('LOWER(name) = ?', ['super_admin'])->count());

        $editor->givePermissionTo('ticket.view.all');
        $this->actingAs($editor->fresh());
        Livewire::test(EditRole::class, ['record' => $role->id])->fillForm(['custom_permissions' => ['ticket.view.all']])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['ticket.view.all'], $role->fresh()->permissions->pluck('name')->all());
    }

    // ── Files and addresses ─────────────────────────────────────────────

    public function test_attachment_opens_only_for_those_who_see_the_request(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->buildTemporaryUrlsUsing(fn (string $path, $expires): string => 'https://depo.example/'.$path.'?bitis='.$expires->timestamp);
        [, $supervisor] = $this->person();
        [$requesterEmployee, $requester] = $this->person();
        [, $stranger] = $this->person();
        $team = Team::factory()->create(['supervisor_employee_id' => $supervisor->employee->id]);
        $this->actingAs($requester);
        $ticket = app(TicketWorkflowService::class)->open($requester, $team, TaskPriorityEnum::Medium, 'Klima su akıtıyor.');
        $media = $ticket->addMedia(UploadedFile::fake()->image('foto.jpg'))->toMediaCollection('task_attachments');
        $url = route('attachments.show', $media->id);

        $this->assertStringContainsString('bitis=', $this->get($url)->assertRedirect()->headers->get('Location'));
        $this->actingAs($stranger)->get($url)->assertNotFound();

        $requesterEmployee->update(['status' => ActiveStatusEnum::INACTIVE]);
        $this->actingAs($requester->fresh())->get($url)->assertRedirect(route('login'));

        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_forged_host_headers_do_not_change_our_links(): void
    {
        $page = $this->withHeaders(['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Prefix' => '/evil'])->get(route('login'))->assertOk();

        $this->assertStringNotContainsString('evil', $page->getContent());
    }

    public function test_pages_carry_the_security_headers(): void
    {
        $this->get(route('login'))
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->assertStringNotContainsString('Access-Control-Allow-Origin', file_get_contents(base_path('.docker/nginx.conf')));
        $this->assertFalse(config('filesystems.disks.local.serve'));
    }

    /**
     * A new address must be put here on purpose to be open without sign-in.
     */
    public function test_every_address_needs_a_sign_in_except_the_known_ones(): void
    {
        // health: for monitors; tells only ok / silent / down (HealthController).
        $open = ['up', 'health', 'auth', 'auth/keycloak', 'auth/callback', 'firebase-messaging-sw.js', 'livewire/livewire.js', 'livewire/livewire.min.js.map',
            'livewire/update', 'livewire/upload-file', 'livewire/preview-file/{filename}', 'logout',
            // Filament's own: behind "auth" through the filament.actions group.
            'filament/exports/{export}/download', 'filament/imports/{import}/failed-rows/download'];

        $unguarded = collect(app('router')->getRoutes()->getRoutes())
            ->reject(fn ($route): bool => in_array($route->uri(), $open, true))
            ->reject(fn ($route): bool => collect($route->gatherMiddleware())->contains(fn ($m): bool => is_string($m)
                && ($m === 'auth' || $m === 'mobile.auth' || str_contains($m, 'Authenticate') && ! str_contains($m, 'AuthenticateSession'))))
            ->map(fn ($route): string => $route->uri())->unique()->values()->all();

        $this->assertSame([], $unguarded);
    }
}

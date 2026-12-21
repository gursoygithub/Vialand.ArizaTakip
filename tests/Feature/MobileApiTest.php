<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\UserStatusEnum;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketHold;
use App\Models\User;
use App\Services\FcmService;
use App\Services\MobileTokenService;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use App\Services\TicketCommentService;

/**
 * Mobile API (/api/v1): only a valid GYS mobile token gets in, the TC in it
 * picks the person, and the person acts with their panel account and
 * rights; every step follows the panel's rules.
 */
class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-payload-secret-0123456789';

    private Team $team;

    private Employee $requesterPerson;

    private User $requester;

    private Employee $supervisorPerson;

    private User $supervisor;

    private Employee $techPerson;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00'));
        Notification::fake();
        Storage::fake('s3');
        $this->seed(PermissionSeeder::class);
        $this->mock(FcmService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendToUser')->andReturnNull();
            $mock->shouldReceive('sendToUsers')->andReturnNull();
        });

        config([
            'mobile.enabled' => true,
            'mobile.payload_secret' => self::SECRET,
            'mobile.jwt_secret' => null,
            'mobile.issuer' => 'gys-mobile-auth',
            'mobile.audience' => 'gys-hr-api',
        ]);

        $role = Role::findOrCreate('personel', 'web');
        $role->givePermissionTo(collect(['view_any_team::ticket', 'view_team::ticket', 'create_team::ticket'])
            ->map(fn (string $name) => Permission::findOrCreate($name, 'web')));

        [$this->requesterPerson, $this->requester] = $this->person('11111111110');
        [$this->supervisorPerson, $this->supervisor] = $this->person('22222222220');
        [$this->techPerson, $this->tech] = $this->person('33333333330');

        $this->team = Team::factory()->create(['supervisor_employee_id' => $this->supervisorPerson->id]);
        $this->team->members()->attach($this->techPerson->id);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(string $tc): array
    {
        $email = 'kisi'.$tc.'@example.com';
        $employee = Employee::factory()->create(['tc_no' => $tc, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE]);
        $user = User::factory()->create(['email' => $email, 'tc_no' => $tc, 'username' => 'u'.$tc, 'status' => UserStatusEnum::ACTIVE]);
        $user->assignRole('personel');

        return [$employee, $user];
    }

    /**
     * A token as gys-mobile-auth issues it: HS256 JWT, TC in reqId
     * (AES-256-GCM, key = sha256(secret) hex, first 32 characters).
     *
     * @param  array<string, mixed>  $claims
     */
    private function token(string $tc, array $claims = [], ?string $secret = null, string $alg = 'HS256'): string
    {
        $secret ??= self::SECRET;
        $key = substr(hash('sha256', $secret), 0, 32);
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($tc, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        $now = now()->getTimestamp();

        $header = MobileTokenService::base64UrlEncode(json_encode(['alg' => $alg, 'typ' => 'JWT']));
        $payload = MobileTokenService::base64UrlEncode(json_encode(array_merge([
            'id' => 397, 'collection' => 'users', 'iss' => 'gys-mobile-auth', 'aud' => 'gys-hr-api',
            'reqId' => MobileTokenService::base64UrlEncode($iv.$cipher.$tag),
            'iat' => $now, 'exp' => $now + 8 * 3600,
        ], $claims)));

        // Signed with the same derived key, as gys-mobile-auth does.
        return "{$header}.{$payload}.".MobileTokenService::base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", $key, true));
    }

    private function api(string $method, string $uri, string $tc, array $data = []): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token($tc), 'Accept' => 'application/json'])
            ->json($method, '/api/v1/'.ltrim($uri, '/'), $data);
    }

    private function openTicket(): Ticket
    {
        $this->actingAs($this->requester);
        $ticket = app(TicketWorkflowService::class)->open($this->requester, $this->team, TaskPriorityEnum::High, 'Klima su akıtıyor, bakılması lazım.');
        auth()->logout();

        return $ticket;
    }

    // ── Token ───────────────────────────────────────────────────────────

    public function test_the_api_is_closed_until_switched_on_with_a_secret(): void
    {
        config(['mobile.enabled' => false]);
        $this->api('GET', 'me', '11111111110')->assertStatus(503)->assertJsonPath('code', 'api_disabled');

        config(['mobile.enabled' => true, 'mobile.payload_secret' => null]);
        $this->api('GET', 'me', '11111111110')->assertStatus(503);
    }

    public function test_a_valid_token_signs_in_the_person_by_the_tc_inside(): void
    {
        $this->api('GET', 'me', '11111111110')
            ->assertOk()
            ->assertJsonPath('data.id', $this->requester->id)
            ->assertJsonPath('data.permissions.create_requests', true);
    }

    public function test_forged_expired_or_foreign_tokens_are_refused(): void
    {
        $valid = $this->token('11111111110');
        [$header, $payload] = explode('.', $valid);
        $claims = json_decode(MobileTokenService::base64UrlDecode($payload), true);

        $cases = [
            'token_missing' => null,
            'token_malformed' => 'bozuk-token',
            'token_signature' => $this->token('11111111110', secret: 'baska-bir-anahtar'),
            'token_algorithm' => $this->token('11111111110', alg: 'none'),
            'token_expired' => $this->token('11111111110', ['exp' => now()->subMinutes(5)->getTimestamp()]),
            'token_not_yet_valid' => $this->token('11111111110', ['iat' => now()->addHour()->getTimestamp()]),
            'token_issuer' => $this->token('11111111110', ['iss' => 'baska-sistem']),
            'token_audience' => $this->token('11111111110', ['aud' => 'baska-api']),
            // Someone else's TC pasted into a signed token's claims breaks the signature.
            'token_signature ' => $header.'.'.MobileTokenService::base64UrlEncode(json_encode(array_merge($claims, ['reqId' => json_decode(MobileTokenService::base64UrlDecode(explode('.', $this->token('22222222220'))[1]), true)['reqId']]))).'.'.explode('.', $valid)[2],
            'token_tc' => $this->token('11111111110', ['reqId' => MobileTokenService::base64UrlEncode(random_bytes(40))]),
        ];

        foreach ($cases as $code => $token) {
            $this->withHeaders(array_filter(['Authorization' => $token ? 'Bearer '.$token : null, 'Accept' => 'application/json']))
                ->getJson('/api/v1/me')
                ->assertStatus(401)
                ->assertJsonPath('code', trim($code));
        }
    }

    public function test_a_token_signed_with_the_raw_secret_is_refused(): void
    {
        $token = $this->token('11111111110');
        [$header, $payload] = explode('.', $token);
        $rawSigned = "{$header}.{$payload}.".MobileTokenService::base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", self::SECRET, true));

        $this->withHeaders(['Authorization' => 'Bearer '.$rawSigned])->getJson('/api/v1/me')->assertStatus(401)->assertJsonPath('code', 'token_signature');
    }

    public function test_the_signing_key_can_differ_from_the_payload_secret(): void
    {
        config(['mobile.jwt_secret' => 'ayri-imza-anahtari']);

        $this->api('GET', 'me', '11111111110')->assertStatus(401)->assertJsonPath('code', 'token_signature');

        $token = $this->token('11111111110');
        [$header, $payload] = explode('.', $token);
        $resigned = "{$header}.{$payload}.".MobileTokenService::base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", 'ayri-imza-anahtari', true));

        $this->withHeaders(['Authorization' => 'Bearer '.$resigned])->getJson('/api/v1/me')->assertOk();
    }

    // ── Person and account ──────────────────────────────────────────────

    public function test_unknown_or_inactive_people_and_closed_accounts_are_refused(): void
    {
        $this->api('GET', 'me', '99999999990')->assertStatus(403)->assertJsonPath('code', 'person_not_found');

        $this->techPerson->update(['status' => ActiveStatusEnum::INACTIVE]);
        $this->api('GET', 'me', '33333333330')->assertStatus(403)->assertJsonPath('code', 'person_inactive');

        $this->supervisor->update(['status' => UserStatusEnum::INACTIVE]);
        $this->api('GET', 'me', '22222222220')->assertStatus(403)->assertJsonPath('code', 'account_inactive');
    }

    public function test_someone_without_an_account_gets_one_with_the_default_role(): void
    {
        $person = Employee::factory()->create(['tc_no' => '44444444440', 'email' => 'yeni.kisi@example.com', 'status' => ActiveStatusEnum::ACTIVE, 'keycloak_sub' => '0d1f6d5e-0000-4000-8000-000000000001']);

        $this->api('GET', 'me', '44444444440')
            ->assertOk()
            ->assertJsonPath('data.permissions.create_requests', true)
            ->assertJsonPath('data.permissions.view_all_requests', false);

        $account = User::withoutGlobalScopes()->where('tc_no', '44444444440')->firstOrFail();
        $this->assertSame('yeni.kisi', $account->username);
        $this->assertSame('0d1f6d5e-0000-4000-8000-000000000001', $account->keycloak_sub);
        $this->assertTrue($account->hasRole('default'));
        $this->assertSame($person->id, $account->employee->id);

        $this->api('GET', 'me', '44444444440')->assertOk();
        $this->assertSame(1, User::withoutGlobalScopes()->where('tc_no', '44444444440')->count(), 'the account is reused');
    }

    public function test_the_signed_email_fills_a_person_hr_knows_without_one(): void
    {
        $person = Employee::factory()->create(['tc_no' => '77777777770', 'email' => '', 'status' => ActiveStatusEnum::ACTIVE]);
        $token = $this->token('77777777770', ['email' => 'Kemal.Murat@example.com']);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email', 'kemal.murat@example.com');

        $this->assertSame('kemal.murat@example.com', $person->fresh()->email);
        $this->assertSame('kemal.murat', User::withoutGlobalScopes()->where('tc_no', '77777777770')->value('username'));
    }

    public function test_a_placeholder_account_gets_the_real_email_later(): void
    {
        Employee::factory()->create(['tc_no' => '88888888880', 'email' => '', 'status' => ActiveStatusEnum::ACTIVE]);
        $this->api('GET', 'me', '88888888880')->assertOk();
        $this->assertStringEndsWith('@mobil.invalid', User::withoutGlobalScopes()->where('tc_no', '88888888880')->value('email'));

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token('88888888880', ['email' => 'gec.gelen@example.com'])])->getJson('/api/v1/me')->assertOk();

        $this->assertSame('gec.gelen@example.com', User::withoutGlobalScopes()->where('tc_no', '88888888880')->value('email'));
    }

    public function test_an_email_another_active_person_holds_is_not_taken(): void
    {
        $person = Employee::factory()->create(['tc_no' => '99999999990', 'email' => '', 'status' => ActiveStatusEnum::ACTIVE]);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token('99999999990', ['email' => 'kisi11111111110@example.com'])])->getJson('/api/v1/me')->assertOk();

        $this->assertSame('', $person->fresh()->email);
    }

    public function test_an_existing_panel_account_is_reused_by_email_and_gets_the_tc(): void
    {
        Employee::factory()->create(['tc_no' => '55555555550', 'email' => 'panel.kullanici@example.com', 'status' => ActiveStatusEnum::ACTIVE]);
        $panel = User::factory()->create(['email' => 'panel.kullanici@example.com', 'username' => 'panel.kullanici', 'tc_no' => null, 'status' => UserStatusEnum::ACTIVE]);

        $this->api('GET', 'me', '55555555550')->assertOk()->assertJsonPath('data.id', $panel->id);
        $this->assertSame('55555555550', $panel->fresh()->tc_no);
    }

    // ── Rights ──────────────────────────────────────────────────────────

    public function test_requests_need_the_same_permissions_as_in_the_panel(): void
    {
        $this->requester->syncRoles([]);

        $this->api('GET', 'tickets', '11111111110')->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->api('POST', 'tickets', '11111111110', ['team_id' => $this->team->id])->assertStatus(403);
    }

    public function test_a_request_the_person_may_not_see_is_not_found(): void
    {
        $ticket = $this->openTicket();
        [, $outsider] = $this->person('66666666660');

        $this->api('GET', "tickets/{$ticket->id}", '66666666660')->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->api('POST', "tickets/{$ticket->id}/actions/comment", '66666666660', ['note' => 'Merhaba'])->assertNotFound();
        $this->assertNotNull($outsider);
    }

    // ── Lists and forms ─────────────────────────────────────────────────

    public function test_me_lists_the_panel_tabs_and_lookups_build_the_form(): void
    {
        $this->openTicket();

        $this->api('GET', 'me', '22222222220')
            ->assertOk()
            ->assertJsonPath('data.tabs.0.key', 'assigned')
            ->assertJsonFragment(['key' => 'supervised', 'count' => 1]);

        $this->api('GET', 'lookups', '11111111110')
            ->assertOk()
            ->assertJsonPath('data.ticket_types.0.teams.0.id', $this->team->id)
            ->assertJsonStructure(['data' => ['areas', 'own_company_id', 'priorities', 'statuses', 'hold_reasons', 'rejection_reasons', 'exemption_reasons']]);
    }

    public function test_the_list_follows_the_tabs_and_filters(): void
    {
        $ticket = $this->openTicket();

        $this->api('GET', 'tickets?tab=created', '11111111110')->assertOk()->assertJsonPath('data.0.ticket_no', $ticket->ticket_no);
        $this->api('GET', 'tickets?tab=supervised', '22222222220')->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', 'tickets?tab=created&status[]='.TaskStatusEnum::CLOSED->value, '11111111110')->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', 'tickets?tab=all&search='.$ticket->ticket_no, '22222222220')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_list_tells_which_notes_are_new(): void
    {
        $ticket = $this->openTicket();
        app(\App\Services\TicketCommentService::class)->addComment($ticket, $this->requester, 'Hâlâ akıtıyor.');
        $row = fn () => $this->api('GET', 'tickets?tab=supervised', '22222222220')->assertOk();

        $row()->assertJsonPath('data.0.notes_count', 1)->assertJsonPath('data.0.new_notes_count', 1);
        $this->api('GET', "tickets/{$ticket->id}", '22222222220')->assertOk()->assertJsonMissingPath('data.new_notes_count');
        $row()->assertJsonPath('data.0.notes_count', 1)->assertJsonPath('data.0.new_notes_count', 0);
    }

    // ── Opening ─────────────────────────────────────────────────────────

    public function test_a_request_is_opened_with_attachments_and_validation_speaks_turkish(): void
    {
        $this->api('POST', 'tickets', '11111111110', ['team_id' => $this->team->id, 'priority' => 2, 'description' => 'kısa'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['description']);

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->token('11111111110'), 'Accept' => 'application/json'])
            ->post('/api/v1/tickets', [
                'team_id' => $this->team->id,
                'priority' => TaskPriorityEnum::High->value,
                'description' => "Yazıcı kağıt sıkıştırıyor.\n<script>alert(1)</script>",
                'attachments' => [UploadedFile::fake()->image('ariza.jpg')],
            ]);

        $response->assertCreated()->assertJsonPath('data.status.value', TaskStatusEnum::OPEN->value);
        $ticket = Ticket::query()->findOrFail($response->json('data.id'));
        $this->assertSame($this->requester->id, (int) $ticket->created_by);
        $this->assertStringNotContainsString('<script>', $ticket->description);
        $this->assertCount(1, $ticket->getMedia('task_attachments'));
        $this->assertContains('cancel', $response->json('data.actions'));
        // An app not updated yet sends no subject: the request opens without one.
        $this->assertNull($ticket->title);
    }

    public function test_the_app_may_send_a_subject_and_reads_it_back(): void
    {
        $response = $this->api('POST', 'tickets', '11111111110', [
            'team_id' => $this->team->id,
            'priority' => TaskPriorityEnum::Medium->value,
            'title' => '  Yazıcı çıktı vermiyor  ',
            'description' => 'Yazıcı kağıt sıkıştırıyor, bakılması lazım.',
        ])->assertCreated()->assertJsonPath('data.title', 'Yazıcı çıktı vermiyor');

        $this->api('GET', 'tickets?tab=created&search=çıktı', '11111111110')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Yazıcı çıktı vermiyor');
        $this->api('POST', 'tickets', '11111111110', [
            'team_id' => $this->team->id,
            'priority' => TaskPriorityEnum::Medium->value,
            'title' => str_repeat('a', 151),
            'description' => 'Yazıcı kağıt sıkıştırıyor, bakılması lazım.',
        ])->assertStatus(422)->assertJsonValidationErrors(['title']);
        $this->assertSame('Yazıcı çıktı vermiyor', Ticket::query()->findOrFail($response->json('data.id'))->title);
        $this->assertDatabaseMissing('tickets', ['title' => str_repeat('a', 151)]);
    }

    // ── Steps ───────────────────────────────────────────────────────────

    public function test_a_request_goes_through_its_whole_life_from_the_app(): void
    {
        $ticket = $this->openTicket();
        $path = "tickets/{$ticket->id}/actions";

        $this->api('GET', "tickets/{$ticket->id}", '11111111110')->assertOk()->assertJsonPath('data.actions', ['comment', 'cancel']);
        $this->api('POST', "{$path}/assign", '11111111110', ['employee_id' => $this->techPerson->id])->assertForbidden();

        $options = $this->api('GET', "tickets/{$ticket->id}/options", '22222222220')->assertOk();
        $this->assertContains($this->techPerson->id, collect($options->json('data.assignees'))->pluck('id')->all());

        $this->api('POST', "{$path}/assign", '22222222220', ['employee_id' => $this->techPerson->id])->assertOk()->assertJsonPath('data.status.value', TaskStatusEnum::ASSIGNED->value);
        $this->api('POST', "{$path}/start_work", '33333333330')->assertOk()->assertJsonPath('data.status.value', TaskStatusEnum::IN_PROGRESS->value);
        // An updated app must send the note; an app not updated yet gets it written in.
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token('33333333330'), 'Accept' => 'application/json', 'X-Client-Features' => 'steps-v2'])
            ->postJson("/api/v1/{$path}/hold", ['reason' => 'awaiting_parts'])->assertStatus(422)->assertJsonValidationErrors(['note']);
        $this->flushHeaders();
        $this->api('POST', "{$path}/hold", '33333333330', ['reason' => 'awaiting_parts'])->assertOk()->assertJsonPath('data.status.value', TaskStatusEnum::ON_HOLD->value);
        $this->assertSame(__('ui.hold_note_from_old_app'), TicketHold::query()->latest('id')->value('note'));
        $this->api('POST', "{$path}/resume", '33333333330')->assertOk();
        $this->api('POST', "{$path}/comment", '11111111110', ['note' => 'Ne zaman biter?'])->assertOk();
        $this->api('POST', "{$path}/resolve", '33333333330', ['note' => 'Parça değişti.'])->assertOk()->assertJsonPath('data.status.value', TaskStatusEnum::RESOLVED->value);
        $this->api('POST', "{$path}/confirm", '11111111110', ['satisfaction' => 2])->assertStatus(422)->assertJsonValidationErrors(['comment']);
        $this->api('POST', "{$path}/confirm", '11111111110', ['satisfaction' => 5])->assertOk()->assertJsonPath('data.status.value', TaskStatusEnum::CLOSED->value);

        $history = $this->api('GET', "tickets/{$ticket->id}", '11111111110')->json('data.history');
        $this->assertContains('Ne zaman biter?', collect($history)->pluck('note')->all());
    }

    public function test_a_step_not_allowed_now_is_refused_and_workflow_errors_are_explained(): void
    {
        $ticket = $this->openTicket();

        $this->api('POST', "tickets/{$ticket->id}/actions/start_work", '33333333330')->assertForbidden();
        $this->api('POST', "tickets/{$ticket->id}/actions/assign", '22222222220', ['employee_id' => $this->requesterPerson->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'workflow');
    }

    public function test_after_a_transfer_the_old_supervisor_is_sent_back_to_the_list(): void
    {
        $ticket = $this->openTicket();
        $other = Team::factory()->create(['ticket_type_id' => $this->team->ticket_type_id]);

        $this->api('POST', "tickets/{$ticket->id}/actions/transfer", '22222222220', ['team_id' => $other->id, 'reason' => 'Yanlış ekip.'])
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->assertSame($other->id, (int) $ticket->fresh()->team_id);
    }

    public function test_maintenance_mode_answers_in_turkish_with_a_retry_time(): void
    {
        $this->artisan('down', ['--retry' => 60]);

        try {
            $this->api('GET', 'me', '11111111110')
                ->assertStatus(503)
                ->assertJsonPath('code', 'maintenance')
                ->assertJsonPath('message', __('ui.mobile_maintenance'))
                ->assertHeader('Retry-After', '60');
        } finally {
            $this->artisan('up');
        }
    }

    public function test_the_phone_push_token_is_registered_and_removed(): void
    {
        $this->api('POST', 'devices', '11111111110', ['token' => 'fcm-telefon-1'])->assertOk();
        $this->assertTrue(FcmToken::query()->where('user_id', $this->requester->id)->where('is_active', true)->exists());

        $this->api('DELETE', 'devices', '11111111110', ['token' => 'fcm-telefon-1'])->assertOk();
        $this->assertFalse(FcmToken::query()->where('user_id', $this->requester->id)->where('is_active', true)->exists());
    }

    public function test_a_phone_is_registered_as_mobile_and_an_expo_token_is_not_kept(): void
    {
        $this->api('POST', 'devices', '11111111110', ['token' => 'fcm-telefon-1', 'platform' => 'ios'])->assertOk();
        $this->assertTrue(FcmToken::query()->where('channel', 'mobile')->where('platform', 'ios')->exists());

        $this->api('POST', 'devices', '11111111110', ['token' => 'ExponentPushToken[abc]'])->assertOk();
        $this->api('POST', 'devices', '11111111110', ['token' => 'x', 'platform' => 'windows'])->assertStatus(422);
        $this->assertSame(1, FcmToken::query()->count());
    }

    public function test_the_token_check_command_never_prints_the_tc(): void
    {
        $this->artisan('mobile:token-check', ['token' => $this->token('11111111110')])
            ->expectsOutputToContain('11*******10')
            ->doesntExpectOutputToContain('11111111110')
            ->assertExitCode(0);
    }

    public function test_me_lists_the_hr_managers_and_opening_can_inform_them(): void
    {
        $unit = OrgUnit::create(['node_id' => (string) Str::uuid(), 'name' => 'BİLGİ İŞLEM', 'hr_event_at' => '2026-12-01 10:00:00.000000']);
        $assignment = fn (bool $manager): array => [['organizationNodeId' => $unit->node_id, 'isManager' => $manager, 'startDate' => '2020-01-01', 'endDate' => '']];
        $this->requesterPerson->update(['organization_assignments' => $assignment(false)]);
        [$managerPerson] = $this->person('77777777770');
        $managerPerson->update(['name' => 'AYŞE ŞEF', 'organization_assignments' => $assignment(true)]);

        $this->api('GET', 'me', '11111111110')
            ->assertOk()
            ->assertJsonPath('data.managers', [['id' => $managerPerson->id, 'name' => 'AYŞE ŞEF']]);
        $this->api('GET', 'me', '77777777770')->assertOk()->assertJsonPath('data.managers', []);

        $this->api('POST', 'tickets', '11111111110', [
            'team_id' => $this->team->id,
            'priority' => TaskPriorityEnum::High->value,
            'description' => 'Yazıcı kağıt sıkıştırıyor, bakılması lazım.',
            'notify_manager' => true,
        ])->assertCreated();

        $this->assertSame([$managerPerson->id], Ticket::query()->latest('id')->first()->watchers()->pluck('employees.id')->all());
    }

    public function test_people_are_added_and_removed_through_the_app(): void
    {
        $ticket = $this->openTicket();
        [$other] = $this->person('88888888880');

        // An app not updated yet only meets the steps it knows.
        $this->api('GET', "tickets/{$ticket->id}", '11111111110')->assertOk()
            ->assertJsonFragment(['actions' => ['comment', 'cancel']]);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token('11111111110'), 'Accept' => 'application/json', 'X-Client-Features' => 'steps-v2'])
            ->getJson("/api/v1/tickets/{$ticket->id}")->assertOk()
            ->assertJsonFragment(['actions' => ['comment', 'cancel', 'add_watchers']]);
        $this->flushHeaders();
        $this->api('POST', "tickets/{$ticket->id}/actions/add_watchers", '11111111110', [])->assertStatus(422);
        $this->api('POST', "tickets/{$ticket->id}/actions/add_watchers", '33333333330', ['watchers' => [$other->id]])->assertForbidden();

        $history = $this->api('POST', "tickets/{$ticket->id}/actions/add_watchers", '11111111110', ['watchers' => [$other->id]])
            ->assertOk()
            ->json('data.history');
        $this->assertSame(['watchers', false], [end($history)['kind'], end($history)['is_comment']]);
        $this->assertSame([$other->id], $ticket->watchers()->pluck('employees.id')->all());

        $this->api('POST', "tickets/{$ticket->id}/actions/remove_watcher", '11111111110', ['employee_id' => $other->id])->assertOk();
        $this->assertSame(0, $ticket->watchers()->count());
    }

    // ── Notes: answers, corrections, the hold ───────────────────────────

    private function heldForRequester(): Ticket
    {
        $ticket = $this->openTicket();
        $workflow = app(TicketWorkflowService::class);
        $workflow->assign($ticket, $this->techPerson, $this->supervisor);
        $workflow->startWork($ticket->fresh(), $this->tech);

        return $workflow->hold($ticket->fresh(), $this->tech, 'awaiting_requester', 'Hangi kattaki klima?');
    }

    private function v2(string $method, string $uri, string $tc, array $data = []): TestResponse
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->token($tc), 'Accept' => 'application/json', 'X-Client-Features' => 'steps-v2'])
            ->json($method, '/api/v1/'.$uri, $data);
        $this->flushHeaders();

        return $response;
    }

    public function test_an_app_not_updated_yet_answers_the_hold_with_any_note(): void
    {
        $ticket = $this->heldForRequester();

        $this->api('POST', "tickets/{$ticket->id}/actions/comment", '11111111110', ['note' => '3. kattaki.'])->assertOk();

        $this->assertSame(TaskStatusEnum::IN_PROGRESS, $ticket->fresh()->status);
    }

    public function test_an_updated_app_answers_the_hold_under_its_question_only(): void
    {
        $ticket = $this->heldForRequester();

        $hold = $this->v2('GET', "tickets/{$ticket->id}", '11111111110')->assertOk()
            ->assertJsonPath('data.hold.waits_for_requester', true)
            ->assertJsonPath('data.hold.can_answer', true)
            ->assertJsonPath('data.hold.note', 'Hangi kattaki klima?')
            ->json('data.hold');
        // The team sees the question but does not answer it.
        $this->v2('GET', "tickets/{$ticket->id}", '33333333330')->assertJsonPath('data.hold.can_answer', false);

        $this->v2('POST', "tickets/{$ticket->id}/actions/comment", '11111111110', ['note' => 'Bakıyorum.'])->assertOk();
        $this->assertSame(TaskStatusEnum::ON_HOLD, $ticket->fresh()->status);

        $this->v2('POST', "tickets/{$ticket->id}/actions/comment", '11111111110', ['note' => '3. kattaki.', 'parent_id' => $hold['history_id']])->assertOk();
        $this->assertSame(TaskStatusEnum::IN_PROGRESS, $ticket->fresh()->status);

        $history = collect($this->v2('GET', "tickets/{$ticket->id}", '11111111110')->json('data.history'));
        $this->assertSame($hold['history_id'], $history->firstWhere('note', '3. kattaki.')['parent_id']);
    }

    public function test_one_corrects_only_their_own_fresh_note(): void
    {
        $ticket = $this->openTicket();
        $note = app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Klima su akıtyor.');

        $row = collect($this->v2('GET', "tickets/{$ticket->id}", '11111111110')->json('data.history'))->firstWhere('id', $note->id);
        $this->assertTrue($row['can_edit']);
        $this->assertNotContains('edit_note', $this->v2('GET', "tickets/{$ticket->id}", '11111111110')->json('data.actions'));

        $this->v2('POST', "tickets/{$ticket->id}/actions/edit_note", '22222222220', ['history_id' => $note->id, 'note' => 'Başkası'])->assertStatus(422);
        $this->v2('POST', "tickets/{$ticket->id}/actions/edit_note", '11111111110', ['history_id' => $note->id, 'note' => 'Klima su akıtıyor.'])->assertOk();

        $this->assertSame('Klima su akıtıyor.', $note->fresh()->note);
        $this->assertNotNull($note->fresh()->edited_at);
        $this->assertSame(['Klima su akıtyor.'], $note->fresh()->revisions->pluck('note')->all());

        $this->travel(TicketCommentService::EDIT_MINUTES + 1)->minutes();
        $this->v2('POST', "tickets/{$ticket->id}/actions/edit_note", '11111111110', ['history_id' => $note->id, 'note' => 'Geç düzeltme'])->assertStatus(422);
    }
}


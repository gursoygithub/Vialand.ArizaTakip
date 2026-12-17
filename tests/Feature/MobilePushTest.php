<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\HoldReasonEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TeamTicketEventEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Pages\ManageGeneralSettings;
use App\Filament\Resources\TeamTicketResource;
use App\Jobs\ProcessTeamTicketSla;
use App\Jobs\SendPush;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Services\FcmService;
use App\Services\TicketCommentService;
use App\Services\TicketWorkflowService;
use App\Settings\GeneralSettings;
use App\Support\MobilePush;
use App\Support\SlaSummary;
use App\Support\SystemAlerts;
use Carbon\CarbonImmutable;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Messaging\CloudMessage;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Pushes to the mobile app: its own Firebase project, a message phones can
 * show, SLA warnings once per target, and on a test site only one person.
 */
class MobilePushTest extends TestCase
{
    use RefreshDatabase;

    private const ONLY = 'KEMAL MURAT DERVENT';

    private User $requester;

    private User $supervisor;

    private User $tech;

    private Employee $techPerson;

    private Team $team;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
        Notification::fake();

        // Any existing file: the Firebase client itself is faked.
        config([
            'services.firebase.credentials' => null,
            'services.firebase.mobile_credentials' => 'composer.json',
            'services.firebase.push_only_to' => null,
        ]);

        [, $this->requester] = $this->person('TALEP SAHIBI');
        [$supervisorPerson, $this->supervisor] = $this->person('EKIP AMIRI');
        [$this->techPerson, $this->tech] = $this->person('EKIP UYESI');

        $this->team = Team::factory()->create(['supervisor_employee_id' => $supervisorPerson->id, 'allow_self_assign' => true]);
        $this->team->members()->attach($this->techPerson->id);
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function person(string $name): array
    {
        $email = fake()->unique()->safeEmail();
        $user = User::factory()->create(['name' => $name, 'email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);

        return [Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE]), $user];
    }

    private function phone(User $user, ?string $token = null): FcmToken
    {
        return FcmToken::upsertForUser($user->id, $token ?? 'fcm-'.$user->id, FcmToken::MOBILE);
    }

    private function open(TaskPriorityEnum $priority = TaskPriorityEnum::Urgent): Ticket
    {
        return app(TicketWorkflowService::class)->open($this->requester, $this->team, $priority, 'Gizli kalması gereken açıklama.');
    }

    private function sweep(): void
    {
        app()->call([new ProcessTeamTicketSla, 'handle']);
    }

    /**
     * Firebase as it would answer; what reaches it lands in $this->sent.
     */
    private function firebase(?\Throwable $error = null): FcmService
    {
        $client = $this->mock(Messaging::class, fn (MockInterface $mock) => $mock->shouldReceive('send')->andReturnUsing(function (CloudMessage $message) use ($error): array {
            if ($error !== null) {
                throw $error;
            }

            $this->sent[] = json_decode(json_encode($message), true);

            return [];
        }));

        $fcm = \Mockery::mock(FcmService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $fcm->shouldReceive('messaging')->andReturn($client);

        return $fcm;
    }

    /**
     * @return array{title: string, body: string, data: array<string, string>}
     */
    private function payload(): array
    {
        return ['title' => 'Başlık', 'body' => 'Metin', 'data' => ['source' => 'ticket', 'ticket_id' => '1']];
    }

    /**
     * Users the queued pushes would reach, with the push type.
     *
     * @return array<int, string>
     */
    private function queued(): array
    {
        return Bus::dispatched(SendPush::class)
            ->map(fn (SendPush $job): string => FcmToken::find($job->tokenId)->user->name.':'.($job->payload['data']['type'] ?? 'web'))
            ->sort()
            ->values()
            ->all();
    }

    // ── Only one person on a test site ──────────────────────────────────

    public function test_on_a_test_site_every_phone_push_goes_to_the_one_named_person(): void
    {
        Bus::fake([SendPush::class]);
        [, $only] = $this->person(self::ONLY);
        collect([$only, $this->requester, $this->supervisor, $this->tech])->each(fn (User $user) => $this->phone($user));
        config(['services.firebase.push_only_to' => self::ONLY]);

        $ticket = app(TicketWorkflowService::class)->assign($this->open(), $this->techPerson, $this->supervisor);
        app(TicketCommentService::class)->addComment($ticket, $this->requester, 'Not');

        $this->assertNotEmpty($this->queued());
        Bus::assertNotDispatched(SendPush::class, fn (SendPush $job): bool => FcmToken::find($job->tokenId)->user_id !== $only->id);
        Bus::assertDispatched(SendPush::class, fn (SendPush $job): bool => $job->payload['body'] === TeamTicketEventEnum::Assigned->description());
        Bus::assertNotDispatched(SendPush::class, fn (SendPush $job): bool => str_contains($job->payload['body'], '→'));
        // One push per event (opened, assigned, note), not one per intended recipient.
        Bus::assertDispatchedTimes(SendPush::class, 3);
    }

    public function test_several_people_can_be_named(): void
    {
        Bus::fake([SendPush::class]);
        [, $first] = $this->person(self::ONLY);
        [, $second] = $this->person('MAHAMOUD BRAHIM ADOUM');
        collect([$first, $second, $this->supervisor])->each(fn (User $user) => $this->phone($user));
        config(['services.firebase.push_only_to' => self::ONLY.', MAHAMOUD BRAHIM ADOUM, OLMAYAN KİŞİ']);

        $this->open();
        $this->assertSame([self::ONLY.':opened', 'MAHAMOUD BRAHIM ADOUM:opened'], $this->queued());

        $fcm = $this->firebase();
        collect([$first, $second, $this->supervisor])->each(fn (User $user) => $fcm->deliver(FcmToken::firstWhere('user_id', $user->id), $this->payload()));
        $this->assertCount(2, $this->sent);
    }

    public function test_nobody_is_reached_when_the_name_is_unknown_or_shared(): void
    {
        Bus::fake([SendPush::class]);
        $this->phone($this->supervisor);

        config(['services.firebase.push_only_to' => 'OLMAYAN KİŞİ']);
        $this->open();

        $this->phone($this->person('AYNI AD')[1]);
        $this->phone($this->person('AYNI AD')[1]);
        config(['services.firebase.push_only_to' => 'AYNI AD']);
        $this->open();

        Bus::assertNotDispatched(SendPush::class);
    }

    public function test_a_push_already_queued_for_somebody_else_is_dropped(): void
    {
        [, $only] = $this->person(self::ONLY);
        config(['services.firebase.push_only_to' => self::ONLY]);
        $fcm = $this->firebase();

        $fcm->deliver($this->phone($this->supervisor), $this->payload());
        $this->assertSame([], $this->sent);

        $fcm->deliver($this->phone($only), $this->payload());
        $this->assertCount(1, $this->sent);
    }

    // ── The message ─────────────────────────────────────────────────────

    public function test_a_phone_gets_a_message_it_can_show(): void
    {
        $ticket = $this->open();
        $push = MobilePush::forEvent(TeamTicketEventEnum::Assigned, $ticket);

        $this->firebase()->deliver($this->phone($this->tech), ['title' => $push->title, 'body' => $push->body, 'data' => $push->data()]);

        $message = $this->sent[0];
        $this->assertSame("Size talep atandı: {$ticket->ticket_no}", $message['notification']['title']);
        $this->assertSame(['source' => 'ticket', 'type' => 'assigned', 'ticket_id' => (string) $ticket->id, 'ticket_no' => $ticket->ticket_no], $message['data']);
        $this->assertSame('default', $message['android']['notification']['channel_id']);
        $this->assertSame('default', $message['apns']['payload']['aps']['sound']);
        $this->assertSame('10', $message['apns']['headers']['apns-priority']);
    }

    public function test_a_browser_still_gets_data_only(): void
    {
        $this->firebase()->deliver(FcmToken::upsertForUser($this->tech->id, 'web-token'), $this->payload());

        $this->assertArrayNotHasKey('notification', $this->sent[0]);
    }

    public function test_the_lock_screen_never_shows_the_text_of_a_note(): void
    {
        Bus::fake([SendPush::class]);
        $ticket = $this->open();
        $this->phone($this->requester);

        app(TicketCommentService::class)->addComment($ticket, $this->supervisor, 'Şifreniz 1234');

        Bus::assertDispatched(SendPush::class, fn (SendPush $job): bool => $job->payload['data']['type'] === 'comment'
            && ! str_contains(json_encode($job->payload, JSON_UNESCAPED_UNICODE), '1234'));
    }

    public function test_nothing_is_queued_without_the_key_file(): void
    {
        Bus::fake([SendPush::class]);
        config(['services.firebase.mobile_credentials' => 'storage/app/private/yok.json']);
        $this->phone($this->supervisor);

        $this->open();

        Bus::assertNotDispatched(SendPush::class);
    }

    // ── Errors ──────────────────────────────────────────────────────────

    public function test_a_dead_token_is_switched_off(): void
    {
        $token = $this->phone($this->tech);
        $this->firebase(new NotFound('Requested entity was not found.'))->deliver($token, $this->payload());
        $this->assertFalse($token->fresh()->is_active);

        $token = $this->phone($this->supervisor);
        $this->firebase(new InvalidMessage('The registration token is not a valid FCM registration token'))->deliver($token, $this->payload());
        $this->assertFalse($token->fresh()->is_active);
    }

    public function test_a_message_we_built_wrong_does_not_cost_the_token(): void
    {
        $token = $this->phone($this->tech);
        $this->firebase(new InvalidMessage('Invalid JSON payload received.'))->deliver($token, $this->payload());

        $this->assertTrue($token->fresh()->is_active);
    }

    public function test_a_temporary_error_is_retried_and_keeps_the_token(): void
    {
        $token = $this->phone($this->tech);

        try {
            $this->firebase(new ServerUnavailable('busy'))->deliver($token, $this->payload());
            $this->fail('must be retried');
        } catch (ServerUnavailable) {
        }

        $this->assertTrue($token->fresh()->is_active);
        $this->assertSame(5, (new SendPush($token->id, $this->payload()))->tries);
    }

    public function test_a_wrong_project_alerts_once_and_keeps_the_token(): void
    {
        Mail::fake();
        $admin = $this->person('SISTEM')[1];
        $admin->givePermissionTo(Permission::findOrCreate(SystemAlerts::PERMISSION, 'web'));
        $token = $this->phone($this->tech);
        $fcm = $this->firebase(new AuthenticationError('SenderId mismatch'));

        $fcm->deliver($token, $this->payload());
        $fcm->deliver($token, $this->payload());

        $this->assertTrue($token->fresh()->is_active);
        Notification::assertSentToTimes($admin, DatabaseNotification::class, 1);
    }

    public function test_an_expo_token_is_switched_off_without_asking_firebase(): void
    {
        $token = $this->phone($this->tech, 'ExponentPushToken[abc]');
        $this->firebase()->deliver($token, $this->payload());

        $this->assertSame([], $this->sent);
        $this->assertFalse($token->fresh()->is_active);
    }

    // ── Devices ─────────────────────────────────────────────────────────

    public function test_registering_again_renews_the_device_and_moves_it_to_the_new_person(): void
    {
        $first = $this->phone($this->tech, 'ayni-telefon');
        $this->travel(10)->days();
        $again = $this->phone($this->tech, 'ayni-telefon');

        $this->assertSame($first->id, $again->id);
        $this->assertTrue($again->fresh()->updated_at->isSameDay(now()));

        $this->phone($this->supervisor, 'ayni-telefon');
        $this->assertFalse($first->fresh()->is_active);
        $this->assertSame([$this->supervisor->id], FcmToken::where('is_active', true)->pluck('user_id')->all());
    }

    public function test_phones_silent_for_sixty_days_are_switched_off(): void
    {
        $old = $this->phone($this->tech);
        $browser = FcmToken::upsertForUser($this->tech->id, 'web-token');
        $this->travel(61)->days();
        $new = $this->phone($this->supervisor);

        $this->assertSame(1, FcmToken::retireUnused());
        $this->assertFalse($old->fresh()->is_active);
        $this->assertTrue($new->fresh()->is_active);
        $this->assertTrue($browser->fresh()->is_active);
    }

    // ── SLA ─────────────────────────────────────────────────────────────

    public function test_sla_pushes_go_out_once_per_target(): void
    {
        collect([$this->requester, $this->supervisor, $this->tech])->each(fn (User $user) => $this->phone($user));
        app(TicketWorkflowService::class)->assign($this->open(), $this->techPerson, $this->supervisor);
        Bus::fake([SendPush::class]);

        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame([], $this->queued(), 'below 80 %');

        $this->travel(2)->minutes();
        $this->sweep();
        $this->sweep();
        $this->assertSame(['EKIP UYESI:sla_response_risk'], $this->queued());
        Bus::assertDispatched(SendPush::class, fn (SendPush $job): bool => $job->payload['body'] === 'İlk yanıt süresinin dolmasına 2 dk kaldı.');

        $this->travel(3)->minutes();
        $this->sweep();
        $this->sweep();
        $this->assertSame(['EKIP AMIRI:sla_response_breached', 'EKIP UYESI:sla_response_breached', 'EKIP UYESI:sla_response_risk'], $this->queued());

        $this->travel(84)->minutes(); // 100 of 120
        $this->sweep();
        $this->sweep();
        $this->assertContains('EKIP UYESI:sla_resolution_risk', $this->queued());

        $this->travel(21)->minutes();
        $this->sweep();
        $this->sweep();
        $this->assertSame([
            'EKIP AMIRI:sla_resolution_breached', 'EKIP AMIRI:sla_response_breached',
            'EKIP UYESI:sla_resolution_breached', 'EKIP UYESI:sla_resolution_risk', 'EKIP UYESI:sla_response_breached', 'EKIP UYESI:sla_response_risk',
        ], $this->queued());
    }

    public function test_the_warning_follows_the_percent_set_in_the_panel(): void
    {
        $this->phone($this->tech);
        app(TicketWorkflowService::class)->assign($this->open(), $this->techPerson, $this->supervisor);
        $settings = app(GeneralSettings::class);
        $settings->sla_warning_percent = 60;
        $settings->save();
        Bus::fake([SendPush::class]);

        $this->travel(8)->minutes(); // 53 % of 15
        $this->sweep();
        $this->assertSame([], $this->queued());

        $this->travel(2)->minutes(); // 67 %
        $this->sweep();
        $this->assertSame(['EKIP UYESI:sla_response_risk'], $this->queued());
        $this->assertSame('İlk yanıt süresinin %60 kadarı doldu.', TeamTicketEventEnum::ResponseWarning->description());

        $this->travel(64)->minutes(); // 74 of 120: 62 %
        $this->assertSame('warning', SlaSummary::for(Ticket::firstOrFail())->tone());
        $this->assertSame('warning', TeamTicketResource::slaColor(Ticket::firstOrFail()));
    }

    public function test_the_percent_is_saved_from_the_settings_screen(): void
    {
        $admin = $this->person('YONETICI')[1];
        $admin->givePermissionTo(Permission::findOrCreate('page_ManageGeneralSettings', 'web'));
        $this->actingAs($admin);

        Livewire::test(ManageGeneralSettings::class)
            ->fillForm(['sla_warning_percent' => 20, 'mail_allowed_domains' => ['example.com']])
            ->call('save')
            ->assertHasFormErrors(['sla_warning_percent'])
            ->fillForm(['sla_warning_percent' => 70])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(70, app(GeneralSettings::class)->refresh()->sla_warning_percent);
    }

    public function test_an_unassigned_request_warns_the_supervisor_and_members_who_may_take_it(): void
    {
        collect([$this->supervisor, $this->tech])->each(fn (User $user) => $this->phone($user));
        $this->open();
        Bus::fake([SendPush::class]);

        $this->travel(13)->minutes();
        $this->sweep();
        $this->assertSame(['EKIP AMIRI:sla_response_risk', 'EKIP UYESI:sla_response_risk'], $this->queued());
    }

    public function test_members_are_left_alone_when_only_the_supervisor_assigns(): void
    {
        $this->team->update(['allow_self_assign' => false]);
        collect([$this->supervisor, $this->tech])->each(fn (User $user) => $this->phone($user));
        $this->open();
        Bus::fake([SendPush::class]);

        $this->travel(13)->minutes();
        $this->sweep();
        $this->assertSame(['EKIP AMIRI:sla_response_risk'], $this->queued());
    }

    public function test_no_sla_push_while_on_hold_and_none_again_after_resuming(): void
    {
        $this->phone($this->tech);
        $workflow = app(TicketWorkflowService::class);
        $ticket = $workflow->startWork($workflow->assign($this->open(), $this->techPerson, $this->supervisor), $this->tech);
        Bus::fake([SendPush::class]);

        $this->travel(100)->minutes();
        $this->sweep();
        $this->assertSame(['EKIP UYESI:sla_resolution_risk'], $this->queued());

        $ticket = $workflow->hold($ticket, $this->tech, HoldReasonEnum::AwaitingParts, 'Kompresör bekleniyor.');
        $this->travel(5)->hours();
        $this->sweep();
        $workflow->resume($ticket, $this->tech);
        $this->sweep();
        $this->assertSame(['EKIP UYESI:sla_resolution_risk'], $this->queued());
    }

    public function test_an_exempted_breach_is_not_escalated(): void
    {
        Permission::findOrCreate('ticket.sla.escalation', 'web');
        $manager = $this->person('YONETICI')[1];
        $manager->givePermissionTo('ticket.sla.escalation');
        $this->phone($manager);
        $ticket = $this->open();
        $this->travel(130)->minutes();
        $this->sweep();
        $ticket->currentCycle()->first()->update(['exempted' => true]);
        Bus::fake([SendPush::class]);

        $this->travel(6)->hours();
        $this->sweep();
        Bus::assertNotDispatched(SendPush::class);
    }
}

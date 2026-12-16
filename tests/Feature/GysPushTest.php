<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\UserStatusEnum;
use App\Jobs\SendPush;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Services\FcmService;
use App\Services\TicketWorkflowService;
use App\Support\MobilePush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Facades\Kafka;
use Tests\TestCase;

/**
 * Pushes handed to GYS's Notification service over Kafka (PUSH_VIA_GYS).
 */
class GysPushTest extends TestCase
{
    use RefreshDatabase;

    private const TOPIC = 'erp.notification.requested.v1';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Kafka::fake();
        config([
            'services.gys_push.enabled' => true,
            'services.firebase.credentials' => null,
            'services.firebase.mobile_credentials' => null,
            'services.firebase.push_only_to' => null,
            'hr.kafka.brokers' => 'broker:9094',
            'hr.kafka.security_protocol' => 'SASL_SSL',
        ]);
    }

    private function user(string $name): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE, 'keycloak_sub' => (string) Str::uuid()]);

        return User::factory()->create(['name' => $name, 'email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ProducerMessage $message): array
    {
        $body = $message->getBody();

        return is_array($body) ? $body : json_decode((string) $body, true);
    }

    public function test_pushes_are_queued_without_a_firebase_key(): void
    {
        Bus::fake([SendPush::class]);
        $supervisor = $this->user('EKIP AMIRI');
        $team = Team::factory()->create(['supervisor_employee_id' => Employee::firstWhere('name', 'EKIP AMIRI')->id]);
        FcmToken::upsertForUser($supervisor->id, 'phone-token', FcmToken::MOBILE);

        app(TicketWorkflowService::class)->open($this->user('TALEP SAHIBI'), $team, TaskPriorityEnum::Urgent, 'Açıklama');

        Bus::assertDispatched(SendPush::class, fn (SendPush $job): bool => $job->messageId !== '');
    }

    public function test_a_phone_push_goes_to_the_persons_gys_registration(): void
    {
        Bus::fake([SendPush::class]);
        $person = $this->user('EKIP UYESI');
        $sub = $person->employee->keycloak_sub;
        $ticket = Ticket::factory()->create();
        app(FcmService::class)->sendToUser($person, 'Başlık', 'Metin', 'https://x.test', MobilePush::comment($ticket));

        Bus::assertDispatched(SendPush::class, fn (SendPush $job): bool => $job->keycloakId === $sub && $job->payload['data']['type'] === 'comment');

        $pushLog = \Mockery::spy();
        Log::shouldReceive('channel')->with('push')->andReturn($pushLog);
        app(FcmService::class)->deliverToPerson($sub, ['title' => 'Yeni not: TKT-1', 'body' => 'Açın', 'data' => ['source' => 'ticket', 'type' => 'comment', 'ticket_id' => '7', 'ticket_no' => 'TKT-1']], 'id-person');

        $pushLog->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context === [
            'message_id' => 'id-person', 'recipient_type' => 'UserId', 'recipient' => $sub, 'ticket_no' => 'TKT-1', 'type' => 'comment',
        ])->once();

        Kafka::assertPublishedOn(self::TOPIC, null, fn (ProducerMessage $message): bool => $this->body($message)['recipients'] === [['type' => 'UserId', 'value' => $sub]]
            && $this->body($message)['data']['ticket_id'] === '7');
    }

    public function test_a_person_without_a_keycloak_id_gets_no_phone_push_and_a_test_site_reaches_only_the_named(): void
    {
        Bus::fake([SendPush::class]);
        $nobody = $this->user('KIMLIKSIZ');
        $nobody->employee->update(['keycloak_sub' => null]);
        $ticket = Ticket::factory()->create();

        app(FcmService::class)->sendToUser($nobody, 'Başlık', 'Metin', 'https://x.test', MobilePush::comment($ticket));
        Bus::assertNotDispatched(SendPush::class, fn (SendPush $job): bool => $job->keycloakId !== null);

        config(['services.firebase.push_only_to' => 'KEMAL MURAT DERVENT']);
        $this->user('KEMAL MURAT DERVENT');
        app(FcmService::class)->deliverToPerson($this->user('BASKA BIRI')->employee->keycloak_sub, ['title' => 'A', 'body' => 'B', 'data' => []], 'id-x');

        Kafka::assertNothingPublished();
    }

    public function test_a_phone_push_becomes_one_gys_message_for_that_device(): void
    {
        $token = FcmToken::upsertForUser($this->user('EKIP UYESI')->id, 'phone-token', FcmToken::MOBILE);
        $payload = ['title' => 'Size talep atandı: TKT-1', 'body' => 'Açın', 'data' => ['source' => 'ticket', 'type' => 'assigned', 'ticket_id' => '7', 'ticket_no' => 'TKT-1']];

        app(FcmService::class)->deliver($token, $payload, 'b3f1c2d4-0000-4000-8000-000000000001');

        Kafka::assertPublishedOn(self::TOPIC, null, function (ProducerMessage $message): bool {
            $body = $this->body($message);

            return $message->getKey() === 'fdd50a99-b157-4222-933c-760f69ea3b1a'
                && $message->getHeaders()['event-id'] === 'b3f1c2d4-0000-4000-8000-000000000001'
                && $message->getHeaders()['event-type'] === 'notification.requested'
                && $body['channel'] === 'Push'
                && $body['templateCode'] === 'ticket.push'
                && $body['recipients'] === [['type' => 'DeviceToken', 'value' => 'phone-token']]
                && $body['data'] === ['title' => 'Size talep atandı: TKT-1', 'body' => 'Açın', 'source' => 'ticket', 'type' => 'assigned', 'ticket_id' => '7', 'ticket_no' => 'TKT-1']
                && $body['correlationId'] === 'ticket-7';
        });
    }

    public function test_a_browser_link_is_sent_only_when_absolute_https(): void
    {
        $token = FcmToken::upsertForUser($this->user('PANEL')->id, 'web-token');
        app(FcmService::class)->deliver($token, ['title' => 'A', 'body' => 'B', 'data' => ['url' => 'https://dev-ticket.gursoygrup.com.tr/requests/7']], 'id-1');
        app(FcmService::class)->deliver($token, ['title' => 'A', 'body' => 'B', 'data' => ['url' => 'http://localhost/requests/7']], 'id-2');

        Kafka::assertPublishedOn(self::TOPIC, null, fn (ProducerMessage $message): bool => ($this->body($message)['data']['url'] ?? null) === 'https://dev-ticket.gursoygrup.com.tr/requests/7');
        Kafka::assertPublishedOn(self::TOPIC, null, fn (ProducerMessage $message): bool => $this->body($message)['messageId'] === 'id-2' && ! isset($this->body($message)['data']['url']));
    }

    public function test_a_test_site_still_reaches_only_the_named_people(): void
    {
        config(['services.firebase.push_only_to' => 'KEMAL MURAT DERVENT']);
        $this->user('KEMAL MURAT DERVENT');
        $token = FcmToken::upsertForUser($this->user('BASKA BIRI')->id, 'other-phone', FcmToken::MOBILE);

        app(FcmService::class)->deliver($token, ['title' => 'A', 'body' => 'B', 'data' => []], 'id-3');

        Kafka::assertNothingPublished();
    }

    public function test_the_service_worker_uses_this_sites_firebase_project(): void
    {
        config(['services.firebase.project_id' => 'gys-notification', 'services.firebase.api_key' => 'web-key', 'services.firebase.auth_domain' => 'gys-notification.firebaseapp.com', 'services.firebase.storage_bucket' => 'gys-notification.appspot.com']);

        $this->get('/firebase-messaging-sw.js')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=UTF-8')
            ->assertSee('"gys-notification"', false)
            ->assertDontSee('gursoy-ailem-rezervasyon');
    }
}

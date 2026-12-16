<?php

namespace App\Services;

use App\Models\FcmToken;
use App\Support\HrKafka;
use Illuminate\Support\Facades\Log;
use Junges\Kafka\Facades\Kafka;
use RuntimeException;

/**
 * Hands a push to GYS's Notification service (Kafka topic
 * erp.notification.requested.v1), which sends it with Firebase. Browsers
 * are named by the FCM token they registered with us (DeviceToken). Phones
 * are reached through the person: our screens live inside the GYS app, which
 * registers the phone with GYS under the person's Keycloak id (UserId).
 * Title and body travel in data and fill GYS's single template
 * (services.gys_push.template).
 *
 * The same broker account as the HR feed (config hr.kafka) writes here.
 */
class GysPushPublisher
{
    public static function enabled(): bool
    {
        return (bool) config('services.gys_push.enabled');
    }

    /**
     * Phones are reached through the person's GYS registration (UserId),
     * browsers through their own token.
     */
    public static function sendsPhonesByPerson(): bool
    {
        return self::enabled() && (bool) config('services.gys_push.phones_by_person');
    }

    /**
     * Throws when Kafka cannot take the message, so the job tries again.
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    public function publish(FcmToken $token, array $payload, string $messageId): void
    {
        $this->publishTo(['type' => 'DeviceToken', 'value' => $token->token], $payload, $messageId);
    }

    /**
     * @param  array{type: string, value: string}  $recipient  DeviceToken or UserId (Keycloak id)
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    public function publishTo(array $recipient, array $payload, string $messageId): void
    {
        $kafka = config('hr.kafka');
        $push = config('services.gys_push');
        $tenant = (string) $push['tenant_id'];
        $occurredAt = now()->toIso8601ZuluString('microsecond');

        $body = array_filter([
            'messageId' => $messageId,
            'tenantId' => $tenant,
            'sourceService' => $push['source'],
            'channel' => 'Push',
            'templateCode' => $push['template'],
            'culture' => 'tr-TR',
            'recipients' => [$recipient],
            'data' => self::data($payload),
            'priority' => 'Normal',
            'correlationId' => isset($payload['data']['ticket_id']) ? 'ticket-'.$payload['data']['ticket_id'] : null,
            'occurredAt' => $occurredAt,
        ], fn (mixed $value): bool => $value !== null);

        $headers = [
            'event-id' => $messageId,
            'event-type' => 'notification.requested',
            'schema-version' => '1',
            'tenant-id' => $tenant,
            'occurred-at' => $occurredAt,
            'source' => $push['source'],
            'content-type' => 'application/json',
        ];

        $protocol = strtoupper((string) $kafka['security_protocol']);
        $producer = Kafka::publish((string) $kafka['brokers'])
            ->onTopic((string) $push['topic'])
            ->withKafkaKey($tenant)
            ->withHeaders($headers)
            ->withBody($body)
            ->withConfigOptions(['acks' => 'all', 'message.timeout.ms' => 10000, ...HrKafka::sslOptions()]);

        if (str_starts_with($protocol, 'SASL')) {
            $producer = $producer->withSasl((string) $kafka['username'], (string) $kafka['password'], (string) $kafka['sasl_mechanism'], $protocol);
        }

        if (! $producer->send()) {
            throw new RuntimeException('Bildirim Kafka\'ya bırakılamadı.');
        }

        // What GYS needs to trace a push: the message id and who it was
        // for. A browser token is cut short; a Keycloak id is not secret.
        Log::channel('push')->info('Bildirim GYS\'ye bırakıldı.', [
            'message_id' => $messageId,
            'recipient_type' => $recipient['type'],
            'recipient' => $recipient['type'] === 'UserId' ? $recipient['value'] : '…'.substr($recipient['value'], -8),
            'ticket_no' => $payload['data']['ticket_no'] ?? null,
            'type' => $payload['data']['type'] ?? null,
        ]);
    }

    /**
     * Flat values only reach the device; title and body feed the template.
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     * @return array<string, string>
     */
    private static function data(array $payload): array
    {
        $data = ['title' => $payload['title'], 'body' => $payload['body']] + $payload['data'];

        if (isset($data['url']) && ! str_starts_with($data['url'], 'https://')) {
            unset($data['url']);
        }

        return array_map(fn (mixed $value): string => (string) $value, $data);
    }
}

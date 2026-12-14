<?php

namespace App\Services;

use App\Models\FcmToken;
use App\Support\HrKafka;
use Junges\Kafka\Facades\Kafka;
use RuntimeException;

/**
 * Hands a push to GYS's Notification service (Kafka topic
 * erp.notification.requested.v1), which sends it with Firebase. The device
 * is named by its FCM token (recipient type DeviceToken): the apps register
 * their tokens with us, not with GYS. Title and body travel in data and
 * fill GYS's single template (services.gys_push.template).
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
     * Throws when Kafka cannot take the message, so the job tries again.
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    public function publish(FcmToken $token, array $payload, string $messageId): void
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
            'recipients' => [['type' => 'DeviceToken', 'value' => $token->token]],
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

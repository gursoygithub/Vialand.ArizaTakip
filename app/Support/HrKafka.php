<?php

namespace App\Support;

use Junges\Kafka\Contracts\ConsumerBuilder;
use Junges\Kafka\Facades\Kafka;
use RdKafka\Conf;
use RdKafka\Consumer;
use RdKafka\ConsumerTopic;
use RdKafka\Metadata;
use RdKafka\TopicPartition;
use RuntimeException;
use Throwable;

/**
 * librdkafka settings for GYS.HR's broker, from config('hr.kafka'). Used by
 * the checks that talk to Kafka directly (the consumer itself is built by
 * laravel-kafka from the same values).
 */
class HrKafka
{
    /**
     * Errors librdkafka reported while connecting (login, TLS, ACL). Its
     * exceptions often only say "transport failure"; the cause is here.
     *
     * @var array<int, string>
     */
    private static array $errors = [];

    /**
     * The most telling error seen since the last reset: a login, TLS or
     * permission problem beats a generic "brokers are down".
     */
    public static function reason(string $fallback): string
    {
        $specific = collect(self::$errors)->first(fn (string $error): bool => preg_match('/authentication|SASL|SSL|certificate|hostname|authoriz/i', $error) === 1);

        return $specific ?? $fallback;
    }

    public static function resetErrors(): void
    {
        self::$errors = [];
    }

    /**
     * One librdkafka error or log line, without its "broker/thread:" prefix.
     */
    public static function recordError(string $message): void
    {
        self::$errors[] = trim(preg_replace('/^.*?: (?=[A-Z])/', '', $message) ?? $message);
    }

    /**
     * What the broker knows about a topic. When it fails, the real cause (a
     * wrong password, say) waits in the client's queue until it is polled;
     * unpolled, everything looks like a closed firewall.
     */
    public static function metadata(Consumer $client, ConsumerTopic $topic): Metadata
    {
        try {
            return $client->getMetadata(false, $topic, 10000);
        } catch (Throwable $exception) {
            for ($i = 0; $i < 10; $i++) {
                $client->poll(50);
            }

            throw $exception;
        }
    }

    /**
     * TLS options shared by the checks and the consumer.
     *
     * @return array<string, string>
     */
    public static function sslOptions(): array
    {
        $options = [];

        if (filled(config('hr.kafka.ca_location'))) {
            $options['ssl.ca.location'] = (string) config('hr.kafka.ca_location');
        }

        if (! config('hr.kafka.verify_hostname', true)) {
            $options['ssl.endpoint.identification.algorithm'] = 'none';
        }

        return $options;
    }

    /**
     * @param  array<string, string>  $extra  further librdkafka options
     */
    public static function conf(array $extra = []): Conf
    {
        $kafka = config('hr.kafka');
        $protocol = strtoupper((string) $kafka['security_protocol']);

        $conf = new Conf;
        $conf->set('bootstrap.servers', (string) $kafka['brokers']);
        $conf->set('security.protocol', strtolower($protocol));
        $conf->set('socket.timeout.ms', '10000');

        if (str_starts_with($protocol, 'SASL')) {
            $conf->set('sasl.mechanisms', (string) $kafka['sasl_mechanism']);
            $conf->set('sasl.username', (string) $kafka['username']);
            $conf->set('sasl.password', (string) $kafka['password']);
        }

        foreach (self::sslOptions() as $name => $value) {
            $conf->set($name, $value);
        }

        foreach ($extra as $name => $value) {
            $conf->set($name, $value);
        }

        // Keep librdkafka's own error lines off the screen; remember them so
        // the check can name the real cause.
        $conf->setErrorCb(fn ($kafka, int $error, string $reason) => self::recordError($reason));
        $conf->setLogCb(function ($kafka, int $level, string $facility, string $message): void {
            if ($level <= LOG_ERR) {
                self::recordError($message);
            }
        });

        return $conf;
    }

    /**
     * A consumer of HR's broker: manual commit, raw bodies, from the earliest
     * message for a new group, a few retries then stop (Supervisor or the
     * scheduler starts it again).
     *
     * @param  array<int, string>  $topics
     * @param  array<int, TopicPartition>  $assignment  read exactly these instead of joining the group
     */
    /**
     * Every partition of a topic, to be read from $offset (the group's last
     * commit by default). Assigning them by hand instead of joining the
     * group avoids rebalances: with one partition a second reader would
     * otherwise wait for it, and leaving the group can hang the exit.
     *
     * @return array<int, TopicPartition>
     */
    public static function partitions(string $topic, int $offset = RD_KAFKA_OFFSET_STORED): array
    {
        self::resetErrors();
        $client = new Consumer(self::conf());
        $partitions = [];

        foreach (self::metadata($client, $client->newTopic($topic))->getTopics() as $meta) {
            if ($meta->getErr() !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                throw new RuntimeException(rd_kafka_err2str($meta->getErr()));
            }

            foreach ($meta->getPartitions() as $partition) {
                $partitions[] = new TopicPartition($topic, $partition->getId(), $offset);
            }
        }

        return $partitions !== [] ? $partitions : throw new RuntimeException('Topic bulunamadı: '.$topic);
    }

    public static function consumer(array $topics, string $group, array $assignment = []): ConsumerBuilder
    {
        $kafka = config('hr.kafka');
        $protocol = strtoupper((string) $kafka['security_protocol']);

        $builder = Kafka::consumer($topics, $group, $kafka['brokers'])
            ->withManualCommit()
            ->usingDeserializer(new RawKafkaDeserializer)
            ->withOption('auto.offset.reset', 'earliest')
            ->retryFailedMessages(3, 2000)
            ->stopOnFailure();

        $builder = str_starts_with($protocol, 'SASL')
            ? $builder->withSasl((string) $kafka['username'], (string) $kafka['password'], (string) $kafka['sasl_mechanism'], $protocol)
            : $builder->withSecurityProtocol($protocol);

        if ($assignment !== []) {
            $builder = $builder->assignPartitions($assignment);
        }

        foreach (self::sslOptions() as $name => $value) {
            $builder = $builder->withOption($name, $value);
        }

        return $builder;
    }
}

<?php

namespace App\Support;

use RdKafka\Conf;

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
     * @param  array<int, \RdKafka\TopicPartition>  $assignment  read exactly these instead of joining the group
     */
    public static function consumer(array $topics, string $group, array $assignment = []): \Junges\Kafka\Contracts\ConsumerBuilder
    {
        $kafka = config('hr.kafka');
        $protocol = strtoupper((string) $kafka['security_protocol']);

        $builder = \Junges\Kafka\Facades\Kafka::consumer($topics, $group, $kafka['brokers'])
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

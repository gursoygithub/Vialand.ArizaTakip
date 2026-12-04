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

        if (filled($kafka['ca_location'] ?? null)) {
            $conf->set('ssl.ca.location', (string) $kafka['ca_location']);
        }

        foreach ($extra as $name => $value) {
            $conf->set($name, $value);
        }

        return $conf;
    }
}

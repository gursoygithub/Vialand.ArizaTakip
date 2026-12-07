<?php

namespace Tests\Feature;

use App\Console\Commands\ConsumePersonnelCommand;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Consumers\Consumer;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The real Kafka consumer is built the way the HR guide asks: manual
 * commit, read from the start, SASL_SSL with our account and CA. Nothing
 * connects to a broker here; build() only prepares the consumer.
 */
class ConsumePersonnelCommandTest extends TestCase
{
    public function test_the_consumer_is_built_with_manual_commit_from_the_start_over_sasl_ssl(): void
    {
        config([
            'hr.source' => 'kafka',
            'hr.kafka.brokers' => '10.0.0.1:9094',
            'hr.kafka.topic' => 'gys.hr.dev.personnel.v1',
            'hr.kafka.group_id' => 'gys.ticket.personnel',
            'hr.kafka.security_protocol' => 'SASL_SSL',
            'hr.kafka.sasl_mechanism' => 'PLAIN',
            'hr.kafka.username' => 'kullanici',
            'hr.kafka.password' => 'parola',
            'hr.kafka.ca_location' => '/tmp/ca.pem',
            'hr.kafka.tenant_id' => '0b8f6a3e-1d2c-4e5f-9a8b-7c6d5e4f3a21',
        ]);

        $builder = (new ReflectionMethod(ConsumePersonnelCommand::class, 'builder'))->invoke(app(ConsumePersonnelCommand::class));
        $consumer = $builder->build();
        $this->assertInstanceOf(Consumer::class, $consumer);

        /** @var Config $kafkaConfig */
        $kafkaConfig = (new ReflectionProperty(Consumer::class, 'config'))->getValue($consumer);
        $options = $kafkaConfig->getConsumerOptions();

        $this->assertSame('false', $options['enable.auto.commit']);
        $this->assertSame('earliest', $options['auto.offset.reset']);
        $this->assertSame('gys.ticket.personnel', $options['group.id']);
        $this->assertSame('10.0.0.1:9094', $options['bootstrap.servers']);
        $this->assertSame('SASL_SSL', strtoupper($options['security.protocol']));
        $this->assertSame('kullanici', $options['sasl.username']);
        $this->assertSame('/tmp/ca.pem', $options['ssl.ca.location']);
    }
}

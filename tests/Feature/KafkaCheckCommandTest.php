<?php

namespace Tests\Feature;

use App\Console\Commands\KafkaCheckCommand;
use Tests\TestCase;

/**
 * hr:kafka-check stops before touching the network when settings are
 * missing and turns librdkafka errors into the action to take.
 */
class KafkaCheckCommandTest extends TestCase
{
    public function test_missing_settings_are_named_and_nothing_is_tried(): void
    {
        config(['hr.kafka.brokers' => null, 'hr.kafka.tenant_id' => null, 'hr.kafka.username' => null, 'hr.kafka.password' => null, 'hr.kafka.security_protocol' => 'SASL_SSL']);

        $this->artisan('hr:kafka-check')
            ->expectsOutputToContain('HR_KAFKA_BROKERS, HR_KAFKA_TENANT_ID, HR_KAFKA_USERNAME, HR_KAFKA_PASSWORD')
            ->assertExitCode(1);
    }

    public function test_common_errors_say_what_to_do(): void
    {
        $this->assertStringStartsWith('Broker\'a ulaşılamıyor', KafkaCheckCommand::explain('Local: Broker transport failure'));
        $this->assertStringStartsWith('Kullanıcı adı veya parola', KafkaCheckCommand::explain('SASL authentication error: Authentication failed'));
        $this->assertStringStartsWith('Sertifika doğrulanamadı', KafkaCheckCommand::explain('SSL handshake failed: certificate verify failed'));
        $this->assertStringStartsWith('Bu hesabın topic', KafkaCheckCommand::explain('Broker: Topic authorization failed'));
        $this->assertStringStartsWith('Sertifikadaki ad', KafkaCheckCommand::explain('SSL handshake failed: Hostname verification failed'));
        $this->assertSame('başka bir hata', KafkaCheckCommand::explain('başka bir hata'));
    }
}

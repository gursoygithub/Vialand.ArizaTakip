<?php

namespace Tests\Feature;

use App\Console\Commands\KafkaCheckCommand;
use App\Support\HrKafka;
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

    public function test_the_real_cause_wins_over_a_generic_transport_failure(): void
    {
        HrKafka::resetErrors();
        HrKafka::recordError('sasl_ssl://10.50.24.20:9094/bootstrap: SASL authentication error: Authentication failed: Invalid username or password (after 249ms in state AUTH_REQ)');
        HrKafka::recordError('1/1 brokers are down');

        $reason = HrKafka::reason('Local: Broker transport failure');

        $this->assertStringStartsWith('SASL authentication error', $reason);
        $this->assertStringStartsWith('Kullanıcı adı veya parola', KafkaCheckCommand::explain($reason));

        HrKafka::resetErrors();
        $this->assertSame('Local: Broker transport failure', HrKafka::reason('Local: Broker transport failure'));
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

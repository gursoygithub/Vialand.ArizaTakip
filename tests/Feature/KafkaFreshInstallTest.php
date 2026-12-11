<?php

namespace Tests\Feature;

use App\Console\Commands\ConsumePersonnelCommand;
use App\Console\Commands\KafkaCheckCommand;
use App\Console\Commands\SystemDeployCommand;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Consumers\Consumer;
use RdKafka\TopicPartition;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * A new site shares the Kafka group with one that already read the feed:
 * the first install reads everything again, and the other site can be told
 * to stop reading.
 */
class KafkaFreshInstallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hr.source' => 'kafka',
            'hr.kafka.brokers' => '10.0.0.1:9094',
            'hr.kafka.topic' => 'gys.hr.dev.personnel.v1',
            'hr.kafka.group_id' => 'gys.ticket.personnel',
            'hr.kafka.security_protocol' => 'SASL_SSL',
            'hr.kafka.sasl_mechanism' => 'PLAIN',
            'hr.kafka.username' => 'kullanici',
            'hr.kafka.password' => 'parola',
            'hr.kafka.tenant_id' => '0b8f6a3e-1d2c-4e5f-9a8b-7c6d5e4f3a21',
        ]);
    }

    private function deploy(string $method, bool $fresh): mixed
    {
        $command = app(SystemDeployCommand::class);
        (new ReflectionProperty($command, 'fresh'))->setValue($command, $fresh);

        return (new ReflectionMethod($command, $method))->invoke($command);
    }

    public function test_only_a_first_install_reads_the_feed_from_the_start(): void
    {
        Process::fake();

        $this->deploy('readKafkaBacklog', false);
        Process::assertNotRan(fn (PendingProcess $process): bool => in_array('--from-start', (array) $process->command, true));

        $this->deploy('readKafkaBacklog', true);
        Process::assertRan(fn (PendingProcess $process): bool => in_array('--from-start', (array) $process->command, true)
            && in_array('--until-idle', (array) $process->command, true));
    }

    public function test_from_start_assigns_the_first_message_instead_of_joining_the_group(): void
    {
        $command = app(ConsumePersonnelCommand::class);
        $consumer = (new ReflectionMethod($command, 'builder'))
            ->invoke($command, [new TopicPartition('gys.hr.dev.personnel.v1', 0, RD_KAFKA_OFFSET_BEGINNING)])
            ->build();

        /** @var Config $config */
        $config = (new ReflectionProperty(Consumer::class, 'config'))->getValue($consumer);

        $this->assertTrue($config->shouldAssignTopicPartitions());
        $this->assertSame(RD_KAFKA_OFFSET_BEGINNING, $config->getPartitionAssigment()[0]->getOffset());
        $this->assertSame('false', $config->getConsumerOptions()['enable.auto.commit']);
    }

    public function test_from_start_is_refused_for_the_running_consumer(): void
    {
        $this->artisan('hr:consume-personnel --from-start')
            ->expectsOutputToContain('--until-idle ile')
            ->assertExitCode(1);
    }

    public function test_a_paused_feed_is_not_read_and_the_list_stays(): void
    {
        config(['hr.kafka.paused' => true]);
        Process::fake();
        Employee::factory()->create();

        $this->artisan('hr:consume-personnel')
            ->expectsOutputToContain('HR_KAFKA_PAUSED=true')
            ->assertExitCode(0);

        [$status, $detail] = $this->deploy('syncPersonnel', false);
        $this->assertSame('warn', $status);
        $this->assertStringContainsString('durdurulmuş', $detail);
        Process::assertNothingRan();
        $this->assertSame(1, Employee::query()->count());
    }

    public function test_a_paused_feed_blocks_a_first_install(): void
    {
        config(['hr.kafka.paused' => true]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HR_KAFKA_PAUSED=true');
        $this->deploy('syncPersonnel', true);
    }

    public function test_a_missing_group_permission_is_explained(): void
    {
        $this->assertStringStartsWith('Bu hesabın consumer group', KafkaCheckCommand::explain('Broker: Group authorization failed'));
        $this->assertStringStartsWith('Bu hesabın topic', KafkaCheckCommand::explain('Broker: Topic authorization failed'));
    }
}

<?php

namespace App\Console\Commands;

use App\Exceptions\InvalidPersonnelMessageException;
use App\Services\PersonnelEventHandler;
use App\Support\HrKafka;
use App\Support\RawKafkaDeserializer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Junges\Kafka\Contracts\ConsumerBuilder;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\MessageConsumer;
use Junges\Kafka\Facades\Kafka;
use RdKafka\Consumer;
use RdKafka\TopicPartition;
use RuntimeException;
use Throwable;

/**
 * Reads GYS.HR's personnel feed. Runs for good under Supervisor; with
 * --until-idle it stops once every partition is read (first load).
 *
 * Each message is committed only after it was handled. A broken message is
 * kept in hr_failed_messages and committed, so the partition never blocks.
 * A database or network error is retried, then the consumer stops without
 * committing; Supervisor restarts it and the message is read again.
 */
class ConsumePersonnelCommand extends Command
{
    protected $signature = 'hr:consume-personnel
        {--until-idle : Bekleyen mesajlar bitince durur (ilk yükleme ve kurulum için)}
        {--from-start : Grup daha önce nerede kalmış olursa olsun yayını en baştan okur (--until-idle ile)}';

    protected $description = 'GYS.HR personel yayınını (Kafka) okur ve personel listesini günceller';

    public function handle(PersonnelEventHandler $handler): int
    {
        if (config('hr.source') !== 'kafka') {
            $this->components->info('HR_SOURCE=kafka değil; personel Kafka\'dan okunmuyor.');

            return self::SUCCESS;
        }

        if (config('hr.kafka.paused')) {
            $this->components->info('HR_KAFKA_PAUSED=true; personel yayını okunmuyor, liste olduğu gibi kalır.');

            return self::SUCCESS;
        }

        if ($this->option('from-start') && ! $this->option('until-idle')) {
            $this->components->error('--from-start yalnızca --until-idle ile kullanılır.');

            return self::FAILURE;
        }

        if (($missing = self::missingSettings()) !== []) {
            $this->components->error('Eksik ayar: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $outcomes = [];
        $fromStart = (bool) $this->option('from-start');

        try {
            $consumer = $this->builder($fromStart ? $this->partitionsFromStart() : []);
        } catch (Throwable $exception) {
            $this->components->error('Yayın okunamadı: '.KafkaCheckCommand::explain(HrKafka::reason($exception->getMessage())));

            return self::FAILURE;
        }

        $consumer = $consumer
            ->withHandler(function (ConsumerMessage $message, MessageConsumer $consumer) use ($handler, $fromStart, &$outcomes): void {
                $outcome = $this->process($handler, $message);

                // A read from the start leaves the group's position alone:
                // its next consumer carries on from there, and whatever it
                // reads twice is dropped by event id.
                if (! $fromStart) {
                    $consumer->commit($message);
                }

                $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;

                if ($fromStart && array_sum($outcomes) % 200 === 0) {
                    $this->line('  '.number_format(array_sum($outcomes), 0, ',', '.').' mesaj okundu…');
                }
            });

        if ($this->option('until-idle')) {
            $consumer = $consumer->stopAfterLastMessage();
        }

        try {
            $consumer->build()->consume();
        } catch (Throwable $exception) {
            Log::error('İK personel tüketicisi durdu; Supervisor yeniden başlatacak.', ['error' => $exception->getMessage()]);
            $this->components->error('Tüketici durdu: '.$exception->getMessage());

            // A short pause so a broker or database outage does not spin.
            sleep($this->option('until-idle') ? 0 : 10);

            return self::FAILURE;
        }

        $labels = ['processed' => 'işlendi', 'duplicate' => 'tekrar', 'stale' => 'eski', 'ignored' => 'yok sayıldı', 'failed' => 'hatalı'];
        $summary = collect($outcomes)
            ->map(fn (int $count, string $outcome): string => number_format($count, 0, ',', '.').' '.($labels[$outcome] ?? $outcome))
            ->implode(' · ');
        $this->components->info('Personel yayını okundu'.($summary !== '' ? ' · '.$summary : ' · yeni mesaj yok'));

        return self::SUCCESS;
    }

    /**
     * Settings the consumer cannot run without.
     *
     * @return array<int, string>
     */
    public static function missingSettings(): array
    {
        $kafka = config('hr.kafka');
        $required = [
            'HR_KAFKA_BROKERS' => $kafka['brokers'] ?? null,
            'HR_KAFKA_TOPIC' => $kafka['topic'] ?? null,
            'HR_KAFKA_GROUP_ID' => $kafka['group_id'] ?? null,
            'HR_KAFKA_TENANT_ID' => $kafka['tenant_id'] ?? null,
        ];

        if (str_starts_with(strtoupper((string) ($kafka['security_protocol'] ?? '')), 'SASL')) {
            $required['HR_KAFKA_USERNAME'] = $kafka['username'] ?? null;
            $required['HR_KAFKA_PASSWORD'] = $kafka['password'] ?? null;
        }

        return array_keys(array_filter($required, fn (mixed $value): bool => blank($value)));
    }

    /**
     * Every partition of the topic from its first message. Assigned by hand
     * and never committed, so neither the group's position nor another
     * running consumer of the group matters.
     *
     * @return array<int, TopicPartition>
     */
    private function partitionsFromStart(): array
    {
        $topic = (string) config('hr.kafka.topic');

        HrKafka::resetErrors();
        $client = new Consumer(HrKafka::conf());
        $partitions = [];

        foreach ($client->getMetadata(false, $client->newTopic($topic), 10000)->getTopics() as $meta) {
            if ($meta->getErr() !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                throw new RuntimeException(rd_kafka_err2str($meta->getErr()));
            }

            foreach ($meta->getPartitions() as $partition) {
                $partitions[] = new TopicPartition($topic, $partition->getId(), RD_KAFKA_OFFSET_BEGINNING);
            }
        }

        return $partitions !== [] ? $partitions : throw new RuntimeException('Topic bulunamadı: '.$topic);
    }

    /**
     * @param  array<int, TopicPartition>  $assignment  read exactly these instead of joining the group
     */
    private function builder(array $assignment = []): ConsumerBuilder
    {
        $kafka = config('hr.kafka');
        $protocol = strtoupper((string) $kafka['security_protocol']);

        $builder = Kafka::consumer([$kafka['topic']], $kafka['group_id'], $kafka['brokers'])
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

        foreach (HrKafka::sslOptions() as $name => $value) {
            $builder = $builder->withOption($name, $value);
        }

        return $builder;
    }

    private function process(PersonnelEventHandler $handler, ConsumerMessage $message): string
    {
        $headers = PersonnelEventHandler::headers($message->getHeaders());

        try {
            return $handler->handle(is_string($message->getBody()) ? $message->getBody() : null, $headers);
        } catch (InvalidPersonnelMessageException $exception) {
            DB::table('hr_failed_messages')->insert([
                'topic' => (string) $message->getTopicName(),
                'partition' => $message->getPartition(),
                'offset' => $message->getOffset(),
                'message_key' => is_scalar($message->getKey()) ? (string) $message->getKey() : null,
                'event_id' => $headers['message-id'] ?? null,
                'payload' => is_string($message->getBody()) ? $message->getBody() : null,
                'error' => $exception->getMessage(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::warning('İK personel mesajı işlenemedi, kenara alındı.', [
                'event_id' => $headers['message-id'] ?? null,
                'offset' => $message->getOffset(),
                'error' => $exception->getMessage(),
            ]);

            return 'failed';
        }
    }
}

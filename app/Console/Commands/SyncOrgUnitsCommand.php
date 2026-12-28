<?php

namespace App\Console\Commands;

use App\Enums\SystemCheckEnum;
use App\Models\OrgUnit;
use App\Services\OrgUnitService;
use App\Services\SystemHealth;
use App\Support\HrKafka;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RdKafka\Consumer;
use RuntimeException;
use Throwable;

/**
 * Reads HR's organization units from the events feed and brings the teams
 * linked to them up to date. Hourly. It reads the whole feed without
 * joining a consumer group, so nothing is committed and no other reader is
 * affected; a failure leaves everything as it was.
 */
class SyncOrgUnitsCommand extends Command
{
    private const MAX_SECONDS = 120;

    protected $signature = 'hr:sync-units';

    protected $description = 'İK organizasyon birimlerini (Kafka) okur ve birimlere bağlı ekiplerin üyelerini günceller';

    public function handle(OrgUnitService $units): int
    {
        if (blank(config('hr.kafka.events_topic'))) {
            $this->components->info('HR_KAFKA_EVENTS_TOPIC tanımlı değil; organizasyon okunmuyor.');

            return self::SUCCESS;
        }

        if (config('hr.kafka.paused')) {
            $this->components->info('HR_KAFKA_PAUSED=true; organizasyon okunmuyor.');

            return self::SUCCESS;
        }

        try {
            $changed = $units->apply($this->messages((string) config('hr.kafka.events_topic')));
        } catch (Throwable $exception) {
            $reason = KafkaCheckCommand::explain(HrKafka::reason($exception->getMessage()));
            Log::warning('İK organizasyon yayını okunamadı.', ['error' => $reason]);
            SystemHealth::failed(SystemCheckEnum::OrgUnits, $reason);
            $this->components->error('Organizasyon okunamadı: '.$reason);

            return self::FAILURE;
        }

        $teams = $units->syncAllTeams();
        SystemHealth::succeeded(SystemCheckEnum::OrgUnits);
        $this->components->info('Organizasyon okundu · '.OrgUnit::query()->where('is_active', true)->count()." birim · {$changed} değişiklik · ekiplere eklenen: {$teams['added']}, çıkarılan: {$teams['removed']}");

        return self::SUCCESS;
    }

    /**
     * @return \Generator<int, string|null>
     */
    private function messages(string $name): \Generator
    {
        HrKafka::resetErrors();
        $consumer = new Consumer(HrKafka::conf(['enable.partition.eof' => 'true']));
        $topic = $consumer->newTopic($name);
        $partitions = [];

        foreach (HrKafka::metadata($consumer, $topic)->getTopics() as $meta) {
            if ($meta->getErr() !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                throw new RuntimeException('Topic okunamıyor: '.rd_kafka_err2str($meta->getErr()));
            }

            foreach ($meta->getPartitions() as $partition) {
                $partitions[] = $partition->getId();
            }
        }

        $queue = $consumer->newQueue();

        foreach ($partitions as $partition) {
            $topic->consumeQueueStart($partition, RD_KAFKA_OFFSET_BEGINNING, $queue);
        }

        $finished = [];
        $deadline = microtime(true) + self::MAX_SECONDS;

        try {
            while (count($finished) < count($partitions)) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Yayın '.self::MAX_SECONDS.' saniyede bitmedi.');
                }

                $message = $queue->consume(1000);

                if ($message === null || $message->err === RD_KAFKA_RESP_ERR__TIMED_OUT) {
                    continue;
                }

                if ($message->err === RD_KAFKA_RESP_ERR__PARTITION_EOF) {
                    $finished[$message->partition] = true;
                } elseif ($message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
                    yield $message->payload;
                } else {
                    throw new RuntimeException($message->errstr());
                }
            }
        } finally {
            foreach ($partitions as $partition) {
                rescue(fn () => $topic->consumeStop($partition), report: false);
            }
        }
    }
}

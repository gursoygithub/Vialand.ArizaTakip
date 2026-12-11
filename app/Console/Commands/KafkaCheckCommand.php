<?php

namespace App\Console\Commands;

use App\Support\HrKafka;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RdKafka\Consumer;
use RdKafka\ConsumerTopic;
use RdKafka\KafkaConsumer;
use RdKafka\TopicPartition;
use RuntimeException;
use Throwable;

/**
 * Read-only check of the GYS.HR personnel feed, whatever HR_SOURCE says:
 * connection and login, the topic, then a sample of messages read from the
 * start of each partition and the permission on the consumer group.
 * Nothing is written, no offset is committed and no group is joined, so it
 * is safe to run any time. Only
 * counts are printed, never personal data.
 */
class KafkaCheckCommand extends Command
{
    protected $signature = 'hr:kafka-check
        {--messages=50 : En fazla kaç mesaj okunacak}
        {--group= : İzni denenecek consumer group (boşsa HR_KAFKA_GROUP_ID)}
        {--fields : Personel mesajındaki alan adlarını listeler (değerleri asla göstermez)}';

    protected $description = 'Kafka personel yayınını yalnızca okuyarak dener (bağlantı, giriş, topic, örnek mesajlar)';

    public function handle(): int
    {
        if (($missing = ConsumePersonnelCommand::missingSettings()) !== []) {
            $this->components->error('Eksik ayar: '.implode(', ', $missing));

            return self::FAILURE;
        }

        if (! extension_loaded('rdkafka')) {
            $this->components->error('PHP rdkafka eklentisi yok (imaj yeniden derlenmeli).');

            return self::FAILURE;
        }

        $topicName = (string) config('hr.kafka.topic');
        HrKafka::resetErrors();
        $consumer = new Consumer(HrKafka::conf(['enable.partition.eof' => 'true']));
        $topic = $consumer->newTopic($topicName);
        $partitions = [];

        try {
            $this->components->task('Bağlantı, giriş ve topic', function () use ($consumer, $topic, $topicName, &$partitions): void {
                foreach ($consumer->getMetadata(false, $topic, 10000)->getTopics() as $meta) {
                    if ($meta->getErr() !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                        throw new RuntimeException('Topic okunamıyor: '.rd_kafka_err2str($meta->getErr()));
                    }

                    foreach ($meta->getPartitions() as $partition) {
                        $partitions[] = $partition->getId();
                    }
                }

                if ($partitions === []) {
                    throw new RuntimeException('Topic bulunamadı: '.$topicName);
                }
            });
        } catch (Throwable $exception) {
            $this->components->error(self::explain(HrKafka::reason($exception->getMessage())));

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Topic', $topicName.' · '.count($partitions).' bölüm');

        $stats = $this->sample($consumer, $topic, $partitions, max(1, (int) $this->option('messages')));

        if ($stats['error'] !== null) {
            $this->components->error('Mesaj okunamadı: '.self::explain(HrKafka::reason($stats['error'])));

            return self::FAILURE;
        }

        foreach ([
            'Okunan mesaj' => $stats['read'],
            'Personel olayı (hr.personnel.changed.v1)' => $stats['personnel'],
            'Bizim tenant' => $stats['our_tenant'],
            'Başka tenant' => $stats['other_tenant'],
            'Başka olay tipi' => $stats['other_type'],
            'Bozuk / eksik kimlikli' => $stats['broken'],
        ] as $label => $count) {
            $this->components->twoColumnDetail($label, (string) $count);
        }

        if ($stats['read'] === 0) {
            $this->components->warn('Topic\'te okunacak mesaj yok (saklama süresi dolmuş olabilir): ilk yükleme için HR\'dan republish istenmeli.');
        } elseif ($stats['our_tenant'] === 0) {
            $this->components->warn('Bizim tenant\'a ait mesaj yok: HR_KAFKA_TENANT_ID değerini kontrol edin.');
        }

        if ($this->option('fields')) {
            $this->fieldReport($stats['fields']);
        }

        $group = (string) ($this->option('group') ?: config('hr.kafka.group_id'));

        try {
            $position = $this->groupPosition($group, $topicName, $partitions);
        } catch (Throwable $exception) {
            $reason = HrKafka::reason($exception->getMessage());
            $this->components->twoColumnDetail("Consumer group · {$group}", '<fg=red>izin yok ya da doğrulanamadı</>');

            // Messages were just read, so the broker is there: it stays
            // silent about a group the account may not use.
            $this->components->error(Str::contains($reason, 'timed out', true)
                ? "Bu grup için cevap alınamadı; bağlantı çalıştığına göre hesabın bu gruba izni yok görünüyor. ({$reason})"
                : self::explain($reason));

            return self::FAILURE;
        }

        $this->components->twoColumnDetail("Consumer group · {$group}", '<fg=green>izin var</> · '.$position);
        $this->components->info('Okuma ve consumer group yetkisi çalışıyor.');

        return self::SUCCESS;
    }

    /**
     * Field names of the personnel data with how often they are filled and
     * how often they hold an 11-digit number (a TC kimlik no candidate).
     * Values are never shown.
     *
     * @param  array<string, array{present: int, filled: int, tc_like: int}>  $fields
     */
    private function fieldReport(array $fields): void
    {
        if ($fields === []) {
            $this->components->warn('Alan listesi için okunmuş personel mesajı yok.');

            return;
        }

        ksort($fields);
        $this->table(['Alan (data.*)', 'Mesajda', 'Dolu', '11 haneli sayı'], collect($fields)
            ->map(fn (array $count, string $name): array => [$name, $count['present'], $count['filled'], $count['tc_like'] > 0 ? '<fg=yellow>'.$count['tc_like'].'</>' : '0'])
            ->values()
            ->all());

        $candidates = collect($fields)->filter(fn (array $count): bool => $count['tc_like'] > 0)->keys();
        $configured = (string) config('hr.kafka.tc_field');

        if ($candidates->isNotEmpty()) {
            $this->components->info('TC olabilecek alan(lar): '.$candidates->implode(', ').'. Doğru olanı HR_KAFKA_TC_FIELD ile verin.');
        } else {
            $this->components->warn('11 haneli sayı içeren alan yok: okunan mesajlarda TC henüz yok. Republish sonrası --messages ile daha fazla mesaj okuyun.');
        }

        $this->components->twoColumnDetail('HR_KAFKA_TC_FIELD', $configured === '' ? '<fg=gray>tanımlı değil</>' : ($candidates->contains($configured) ? "<fg=green>{$configured} · mesajda var</>" : "<fg=red>{$configured} · okunan mesajlarda yok</>"));
    }

    /**
     * Asks the broker where the group left off. Needs the group permission
     * but joins nothing and changes nothing.
     *
     * @param  array<int, int>  $partitions
     */
    private function groupPosition(string $group, string $topic, array $partitions): string
    {
        HrKafka::resetErrors();
        $client = new KafkaConsumer(HrKafka::conf(['group.id' => $group]));

        $committed = $client->getCommittedOffsets(
            array_map(fn (int $partition): TopicPartition => new TopicPartition($topic, $partition), $partitions),
            10000,
        );

        $started = array_filter($committed, fn (TopicPartition $partition): bool => $partition->getOffset() >= 0);

        return $started === [] ? 'henüz hiç okumamış' : 'daha önce okumuş';
    }

    /**
     * librdkafka's message with what to do about it.
     */
    public static function explain(string $error): string
    {
        $hint = match (true) {
            Str::contains($error, ['transport failure', 'timed out', 'Connection refused'], true) => 'Broker\'a ulaşılamıyor: sunucudan broker adresine ağ erişimi (güvenlik duvarı) açık olmalı.',
            Str::contains($error, ['authentication', 'SASL'], true) => 'Kullanıcı adı veya parola reddedildi (HR_KAFKA_USERNAME / HR_KAFKA_PASSWORD).',
            Str::contains($error, ['hostname', 'Hostname'], true) => 'Sertifikadaki ad, bağlanılan adresle uyuşmuyor: HR_KAFKA_VERIFY_HOSTNAME=false ile ad kontrolü kapatılabilir.',
            Str::contains($error, ['SSL', 'certificate'], true) => 'Sertifika doğrulanamadı: GYS\'den CA dosyasını alıp HR_KAFKA_CA_LOCATION ile verin.',
            Str::contains($error, 'group authorization', true) => 'Bu hesabın consumer group\'u kullanma yetkisi yok (grup için Read ACL).',
            Str::contains($error, ['authorization', 'not authorized'], true) => 'Bu hesabın topic\'i okuma yetkisi yok (Read ACL).',
            default => null,
        };

        return $hint ? "{$hint} ({$error})" : $error;
    }

    /**
     * @param  array<int, int>  $partitions
     * @return array{read: int, personnel: int, our_tenant: int, other_tenant: int, other_type: int, broken: int, error: ?string, fields: array<string, array{present: int, filled: int, tc_like: int}>}
     */
    private function sample(Consumer $consumer, ConsumerTopic $topic, array $partitions, int $limit): array
    {
        $stats = ['read' => 0, 'personnel' => 0, 'our_tenant' => 0, 'other_tenant' => 0, 'other_type' => 0, 'broken' => 0, 'error' => null, 'fields' => []];
        $tenant = Str::lower((string) config('hr.kafka.tenant_id'));
        $queue = $consumer->newQueue();
        $drained = [];
        $deadline = microtime(true) + 30;

        foreach ($partitions as $partition) {
            $topic->consumeQueueStart($partition, RD_KAFKA_OFFSET_BEGINNING, $queue);
        }

        try {
            while ($stats['read'] < $limit && count($drained) < count($partitions) && microtime(true) < $deadline) {
                $message = $queue->consume(1000);

                if ($message === null || $message->err === RD_KAFKA_RESP_ERR__TIMED_OUT) {
                    continue;
                }

                if ($message->err === RD_KAFKA_RESP_ERR__PARTITION_EOF) {
                    $drained[$message->partition] = true;

                    continue;
                }

                if ($message->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                    $stats['error'] = $message->errstr();

                    break;
                }

                $stats['read']++;
                $envelope = json_decode((string) $message->payload, true);

                if (! is_array($envelope) || ! Str::isUuid((string) ($envelope['eventId'] ?? '')) || ! Str::isUuid((string) ($envelope['data']['personnelId'] ?? ''))) {
                    $stats['broken']++;
                } elseif (($envelope['eventType'] ?? null) !== 'hr.personnel.changed.v1') {
                    $stats['other_type']++;
                } else {
                    $stats['personnel']++;
                    Str::lower((string) ($envelope['tenantId'] ?? '')) === $tenant ? $stats['our_tenant']++ : $stats['other_tenant']++;

                    foreach ((array) $envelope['data'] as $name => $value) {
                        $count = $stats['fields'][$name] ?? ['present' => 0, 'filled' => 0, 'tc_like' => 0];
                        $count['present']++;
                        $count['filled'] += filled($value) ? 1 : 0;
                        $count['tc_like'] += is_scalar($value) && preg_match('/^\d{11}$/', trim((string) $value)) === 1 ? 1 : 0;
                        $stats['fields'][$name] = $count;
                    }
                }
            }
        } finally {
            foreach ($partitions as $partition) {
                rescue(fn () => $topic->consumeStop($partition), report: false);
            }
        }

        return $stats;
    }
}

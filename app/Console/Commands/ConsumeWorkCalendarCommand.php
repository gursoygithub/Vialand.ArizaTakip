<?php

namespace App\Console\Commands;

use App\Enums\SystemCheckEnum;
use App\Exceptions\InvalidPersonnelMessageException;
use App\Services\PersonnelEventHandler;
use App\Services\SystemHealth;
use App\Services\TicketWorkflowService;
use App\Services\WorkCalendarEventHandler;
use App\Support\HrKafka;
use App\Support\HrPayloadMask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\MessageConsumer;
use Throwable;

/**
 * Reads GYS.HR's work calendar feed up to the last message, every five
 * minutes from the scheduler. Each message is committed only after it was
 * handled; a broken one is set aside in hr_failed_messages (reported by
 * hr:maintain-personnel) and committed, so the partition never blocks. A
 * database or network error stops without committing; the next run reads
 * the message again. The partitions are assigned by hand rather than by
 * joining the group, so a deploy's read and the scheduled one never wait on
 * each other; a message both read is dropped by calendarVersion.
 */
class ConsumeWorkCalendarCommand extends Command
{
    protected $signature = 'hr:consume-work-calendar';

    protected $description = 'GYS.HR çalışma takvimi yayınını (vardiya, izin) okur';

    public function handle(WorkCalendarEventHandler $handler): int
    {
        $topic = (string) config('hr.kafka.work_calendar_topic');

        if (config('hr.source') !== 'kafka' || $topic === '') {
            $this->components->info('HR_KAFKA_WORK_CALENDAR_TOPIC tanımlı değil; çalışma takvimi okunmuyor.');

            return self::SUCCESS;
        }

        if (config('hr.kafka.paused')) {
            $this->components->info('HR_KAFKA_PAUSED=true; çalışma takvimi okunmuyor.');

            return self::SUCCESS;
        }

        $outcomes = [];

        try {
            HrKafka::consumer([$topic], (string) config('hr.kafka.work_calendar_group_id'), HrKafka::partitions($topic))
                ->withHandler(function (ConsumerMessage $message, MessageConsumer $consumer) use ($handler, &$outcomes): void {
                    $outcome = $this->process($handler, $message);
                    $consumer->commit($message);
                    $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
                })
                ->stopAfterLastMessage()
                ->build()
                ->consume();
        } catch (Throwable $exception) {
            $reason = KafkaCheckCommand::explain(HrKafka::reason($exception->getMessage()));
            Log::warning('İK çalışma takvimi okunamadı.', ['error' => $reason]);
            SystemHealth::failed(SystemCheckEnum::WorkCalendar, $reason);
            $this->components->error('Çalışma takvimi okunamadı: '.$reason);

            return self::FAILURE;
        }

        // New plans move the team clocks: open requests get their
        // deadlines worked out again.
        if (($outcomes['processed'] ?? 0) > 0) {
            if (($moved = app(TicketWorkflowService::class)->refreshDeadlines()) > 0) {
                $outcomes['deadlines'] = $moved;
            }
        }

        SystemHealth::succeeded(SystemCheckEnum::WorkCalendar);

        $labels = ['processed' => 'işlendi', 'duplicate' => 'tekrar', 'stale' => 'eski', 'ignored' => 'yok sayıldı', 'failed' => 'hatalı', 'deadlines' => 'son tarih yenilendi'];
        $summary = collect($outcomes)->map(fn (int $count, string $outcome): string => number_format($count, 0, ',', '.').' '.($labels[$outcome] ?? $outcome))->implode(' · ');
        $this->components->info('Çalışma takvimi okundu'.($summary !== '' ? ' · '.$summary : ' · yeni mesaj yok'));

        return self::SUCCESS;
    }

    private function process(WorkCalendarEventHandler $handler, ConsumerMessage $message): string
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
                'payload' => HrPayloadMask::mask(is_string($message->getBody()) ? $message->getBody() : null),
                'error' => $exception->getMessage(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::warning('İK çalışma takvimi mesajı işlenemedi, kenara alındı.', ['event_id' => $headers['message-id'] ?? null, 'error' => $exception->getMessage()]);

            return 'failed';
        }
    }
}

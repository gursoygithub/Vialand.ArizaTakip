<?php

namespace App\Services;

use App\Exceptions\InvalidPersonnelMessageException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One message of GYS.HR's work calendar feed (hr.work-calendar.changed.v1),
 * following the consumer rules of its guide:
 *
 *  - each eventId is handled once (shared inbox with the personnel feed),
 *  - per (person, company) a calendarVersion not above the last one is
 *    skipped: the only protection against reordering,
 *  - the days from effectiveFrom to effectiveTo replace the local copy as a
 *    whole; days outside are left alone,
 *  - local times are read in the message's time zone; an interval of a
 *    shift that crosses midnight and starts before the shift's start
 *    belongs to the next day,
 *  - unknown fields and interval types are ignored,
 *  - only the configured tenant; nothing personal is logged.
 */
class WorkCalendarEventHandler
{
    public const EVENT_TYPE = 'hr.work-calendar.changed.v1';

    public const SCHEMA_VERSION = 1;

    public function handle(?string $payload, array $headers = []): string
    {
        try {
            $envelope = json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw InvalidPersonnelMessageException::because('Mesaj geçerli JSON değil.');
        }

        if (! is_array($envelope) || ($envelope['eventType'] ?? $headers['message-type'] ?? null) !== self::EVENT_TYPE) {
            return PersonnelEventHandler::IGNORED;
        }

        if (Str::lower((string) ($envelope['tenantId'] ?? $headers['tenant-id'] ?? '')) !== Str::lower((string) config('hr.kafka.tenant_id'))) {
            return PersonnelEventHandler::IGNORED;
        }

        $eventId = Str::lower((string) ($envelope['eventId'] ?? $headers['message-id'] ?? ''));
        $companyId = Str::lower((string) ($envelope['companyId'] ?? $headers['company-id'] ?? ''));
        $data = $envelope['data'] ?? null;
        $personnelId = Str::lower((string) (is_array($data) ? ($data['personnelId'] ?? '') : ''));
        $version = is_array($data) && is_numeric($data['calendarVersion'] ?? null) ? (int) $data['calendarVersion'] : null;

        if (! Str::isUuid($eventId) || ! Str::isUuid($companyId) || ! Str::isUuid($personnelId) || $version === null) {
            throw InvalidPersonnelMessageException::because('eventId, companyId, data.personnelId veya data.calendarVersion eksik/geçersiz.');
        }

        $zone = (string) ($data['timeZone'] ?? '');
        $from = $this->day($data['effectiveFrom'] ?? null, $zone);
        $to = $this->day($data['effectiveTo'] ?? null, $zone);

        if ($from === null || $to === null || $to->lessThan($from) || ! is_array($data['days'] ?? null)) {
            throw InvalidPersonnelMessageException::because('timeZone, effectiveFrom/effectiveTo veya days geçersiz.');
        }

        if ((int) ($envelope['schemaVersion'] ?? self::SCHEMA_VERSION) > self::SCHEMA_VERSION) {
            Log::warning('İK çalışma takvimi mesajı beklenenden yeni şema sürümüyle geldi.', ['event_id' => $eventId, 'schema_version' => $envelope['schemaVersion']]);
        }

        $days = $this->days($data['days'], $zone, $from, $to);

        return DB::transaction(function () use ($eventId, $personnelId, $companyId, $version, $zone, $from, $to, $days, $data): string {
            if (DB::table('hr_inbox_messages')->where('event_id', $eventId)->exists()) {
                return PersonnelEventHandler::DUPLICATE;
            }

            $key = ['personnel_id' => $personnelId, 'company_external_id' => $companyId];
            $state = DB::table('work_calendar_states')->where($key)->lockForUpdate()->first();
            $outcome = PersonnelEventHandler::STALE;

            if ($state === null || $version > (int) $state->calendar_version) {
                DB::table('work_calendar_days')->where($key)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->delete();
                DB::table('work_calendar_intervals')->where($key)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->delete();

                foreach ($days as $day) {
                    DB::table('work_calendar_days')->insert($key + $day['row']);

                    foreach ($day['intervals'] as $interval) {
                        DB::table('work_calendar_intervals')->insert($key + ['date' => $day['row']['date']] + $interval);
                    }
                }

                DB::table('work_calendar_states')->updateOrInsert($key, [
                    'calendar_version' => $version,
                    'time_zone' => $zone,
                    'employment_id' => Str::isUuid((string) ($data['employmentId'] ?? '')) ? Str::lower($data['employmentId']) : null,
                    'updated_at' => now(),
                    'created_at' => $state?->created_at ?? now(),
                ]);
                $outcome = PersonnelEventHandler::PROCESSED;
            }

            DB::table('hr_inbox_messages')->insert([
                'event_id' => $eventId,
                'personnel_id' => $personnelId,
                'occurred_at' => null,
                'outcome' => $outcome,
                'processed_at' => now(),
            ]);

            return $outcome;
        });
    }

    /**
     * Rows to store: each day of the range with its intervals as UTC
     * instants. Days outside the range are dropped.
     *
     * @param  array<int, mixed>  $days
     * @return array<int, array{row: array<string, mixed>, intervals: array<int, array<string, mixed>>}>
     */
    private function days(array $days, string $zone, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];

        foreach ($days as $day) {
            $date = is_array($day) ? $this->day($day['date'] ?? null, $zone) : null;

            if ($date === null || $date->lessThan($from) || $date->greaterThan($to)) {
                continue;
            }

            $shift = is_array($day['shift'] ?? null) ? $day['shift'] : null;
            $shiftStart = $this->time($shift['startTime'] ?? null);
            $crosses = (bool) ($shift['crossesMidnight'] ?? false);
            $intervals = [];

            foreach (is_array($day['intervals'] ?? null) ? $day['intervals'] : [] as $interval) {
                $start = $this->time($interval['start'] ?? null);
                $end = $this->time($interval['end'] ?? null);
                $type = is_string($interval['type'] ?? null) ? Str::upper($interval['type']) : null;

                if ($start === null || $end === null || $type === null) {
                    continue;
                }

                $startsAt = $this->at($date, $start, $crosses && $shiftStart !== null && $start < $shiftStart);
                $endsAt = $this->at($date, $end, $crosses && $shiftStart !== null && $end < $shiftStart);

                if ($endsAt->lessThanOrEqualTo($startsAt)) {
                    $endsAt = $endsAt->addDay();
                }

                $intervals[] = [
                    'starts_at' => $startsAt->utc()->format('Y-m-d H:i:s'),
                    'ends_at' => $endsAt->utc()->format('Y-m-d H:i:s'),
                    'type' => Str::limit($type, 20, ''),
                ];
            }

            $out[] = [
                'row' => [
                    'date' => $date->toDateString(),
                    'is_working_day' => (bool) ($day['isWorkingDay'] ?? false),
                    'is_on_leave' => (bool) ($day['isOnLeave'] ?? false),
                    'is_holiday' => (bool) ($day['isHoliday'] ?? false),
                    'shift_name' => $shift !== null ? Str::limit((string) ($shift['name'] ?? ''), 100, '') : null,
                    'shift_start' => $shiftStart,
                    'shift_end' => $this->time($shift['endTime'] ?? null),
                ],
                'intervals' => $intervals,
            ];
        }

        return $out;
    }

    private function at(CarbonImmutable $date, string $time, bool $nextDay): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $date->addDays($nextDay ? 1 : 0)->setTime($hour, $minute);
    }

    private function day(mixed $value, string $zone): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value, $zone !== '' ? $zone : config('app.timezone')) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }
}

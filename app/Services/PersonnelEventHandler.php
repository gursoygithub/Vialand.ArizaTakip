<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Exceptions\InvalidPersonnelMessageException;
use App\Models\Company;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One message of GYS.HR's personnel feed (hr.personnel.changed.v1): the
 * full current picture of a person. Follows the consumer rules of the HR
 * guide:
 *
 *  - each eventId is handled once (at-least-once delivery repeats),
 *  - an event older than the last one applied to the person is skipped,
 *  - only the configured tenant is processed,
 *  - the person is upserted by personnelId and every field overwritten;
 *    employments and organisation assignments replace the local copy,
 *  - unknown fields and enum values are ignored, never an error,
 *  - nothing personal is logged (only eventId / personnelId / tenantId).
 *
 * Broken messages throw InvalidPersonnelMessageException (set aside by the
 * consumer); database errors bubble up so the message is retried.
 */
class PersonnelEventHandler
{
    public const EVENT_TYPE = 'hr.personnel.changed.v1';

    public const SCHEMA_VERSION = 1;

    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const STALE = 'stale';

    public const IGNORED = 'ignored';

    /**
     * @param  array<string, mixed>  $headers  Kafka headers (message-id, tenant-id, …)
     */
    public function handle(?string $payload, array $headers = []): string
    {
        $envelope = $this->decode($payload);

        if (($envelope['eventType'] ?? $headers['message-type'] ?? null) !== self::EVENT_TYPE) {
            return self::IGNORED;
        }

        $tenantId = Str::lower((string) ($envelope['tenantId'] ?? $headers['tenant-id'] ?? ''));

        if ($tenantId !== Str::lower((string) config('hr.kafka.tenant_id'))) {
            return self::IGNORED;
        }

        $eventId = Str::lower((string) ($envelope['eventId'] ?? $headers['message-id'] ?? ''));
        $data = $envelope['data'] ?? null;
        $personnelId = Str::lower((string) (is_array($data) ? ($data['personnelId'] ?? '') : ''));
        $occurredAt = $this->date($envelope['occurredAt'] ?? null, withTime: true);

        if (! Str::isUuid($eventId) || ! is_array($data) || ! Str::isUuid($personnelId) || $occurredAt === null) {
            throw InvalidPersonnelMessageException::because('eventId, occurredAt veya data.personnelId eksik/geçersiz.');
        }

        if ((int) ($envelope['schemaVersion'] ?? self::SCHEMA_VERSION) > self::SCHEMA_VERSION) {
            Log::warning('İK personel mesajı beklenenden yeni şema sürümüyle geldi.', ['event_id' => $eventId, 'schema_version' => $envelope['schemaVersion']]);
        }

        return DB::transaction(function () use ($eventId, $personnelId, $occurredAt, $data): string {
            if (DB::table('hr_inbox_messages')->where('event_id', $eventId)->exists()) {
                return self::DUPLICATE;
            }

            $employee = Employee::withTrashed()->where('personnel_id', $personnelId)->lockForUpdate()->first();

            $lastEventAt = filled($employee?->hr_event_at) ? CarbonImmutable::parse($employee->hr_event_at, config('app.timezone')) : null;

            if ($lastEventAt !== null && $occurredAt->lessThanOrEqualTo($lastEventAt)) {
                $this->remember($eventId, $personnelId, $occurredAt, self::STALE);

                return self::STALE;
            }

            $employee = $this->apply($employee ?? new Employee, $personnelId, $occurredAt, $data);
            $this->remember($eventId, $personnelId, $occurredAt, self::PROCESSED);

            DB::afterCommit(function () use ($employee): void {
                rescue(fn () => app(LeaverService::class)->personChanged($employee));
                rescue(fn () => app(SupervisorRoleService::class)->syncEmployee($employee->id), report: false);
            });

            return self::PROCESSED;
        });
    }

    /**
     * Whether the person still works here: active in HR and not past the
     * exit date (the exit date is their last working day).
     */
    public static function isWorking(bool $isActive, ?CarbonImmutable $exitDate): bool
    {
        return $isActive && ($exitDate === null || $exitDate->greaterThanOrEqualTo(today()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function apply(Employee $employee, string $personnelId, CarbonImmutable $occurredAt, array $data): Employee
    {
        $exitDate = $this->date($data['exitDate'] ?? null);
        $employments = array_values(array_filter((array) ($data['employments'] ?? []), 'is_array'));
        $email = Str::lower(trim((string) ($data['email'] ?? '')));
        $name = trim(trim((string) ($data['firstName'] ?? '')).' '.trim((string) ($data['lastName'] ?? '')));
        $userId = Str::lower(trim((string) ($data['userId'] ?? '')));

        $working = self::isWorking((bool) ($data['isActive'] ?? false), $exitDate);
        // A leaver's message may come without the account: the known one stays,
        // or their sign-in could no longer be recognised.
        $keycloakSub = Str::isUuid($userId) ? $userId : ($working ? null : $employee->keycloak_sub);

        foreach ($employments as $employment) {
            $this->company($employment['companyId'] ?? null, $employment['companyName'] ?? null);
        }

        $employee->fill([
            'employee_id' => $employee->employee_id ?: $personnelId,
            'personnel_id' => $personnelId,
            'keycloak_sub' => $keycloakSub,
            'registration_number' => $this->text($data['registrationNumber'] ?? null),
            'name' => $name !== '' ? $name : ($this->text($data['registrationNumber'] ?? null) ?? $personnelId),
            'phone' => $this->text($data['mobileNumber'] ?? null),
            'title' => $this->text($data['jobTitle'] ?? null),
            'profession' => $this->text($data['occupation'] ?? null),
            'department' => $this->text($data['department'] ?? null),
            'company_name' => $this->text($data['companyName'] ?? null),
            'company_id' => $this->company($data['companyId'] ?? null, $data['companyName'] ?? null)?->id,
            'exit_date' => $exitDate?->toDateString(),
            'status' => $working ? ActiveStatusEnum::ACTIVE : ActiveStatusEnum::INACTIVE,
            'employments' => $employments,
            'organization_assignments' => array_values(array_filter((array) ($data['organizationAssignments'] ?? []), 'is_array')),
            // Kept to the microsecond: events of the same second stay ordered.
            'hr_event_at' => $occurredAt->format('Y-m-d H:i:s.u'),
        ]);

        // TC kimlik no (mobile app login): only a valid 11-digit value, and a
        // known one is kept when a message comes without it. Never logged.
        if (filled($tcField = config('hr.kafka.tc_field'))) {
            $tc = UserService::tcFrom(data_get($data, $tcField));

            if ($tc !== null) {
                $employee->tc_no = $tc;
            }
        }

        // An address entered in the panel is kept when HR has none.
        if ($email !== '' || ! $employee->exists) {
            $employee->email = $email;
        }

        if (! $employee->exists) {
            $employee->created_by = 1;
        }

        $employee->deleted_at = null;
        $employee->save();

        return $employee;
    }

    private function company(mixed $externalId, mixed $name): ?Company
    {
        $externalId = Str::lower(trim((string) $externalId));
        $name = $this->text($name);

        if (! Str::isUuid($externalId)) {
            return null;
        }

        $normalized = $name !== null ? strtoupper($name) : null;

        $company = Company::withTrashed()->where('external_id', $externalId)->first()
            ?? ($normalized !== null ? Company::withTrashed()->whereNull('external_id')->where('normalized_name', $normalized)->first() : null);

        if ($company === null) {
            return Company::create([
                'external_id' => $externalId,
                'name' => $name ?? $externalId,
                'normalized_name' => $normalized ?? strtoupper($externalId),
                'status' => ActiveStatusEnum::ACTIVE,
                'created_by' => 1,
            ]);
        }

        $company->external_id = $externalId;

        $nameFree = $normalized !== null && ! Company::withTrashed()->whereKeyNot($company->id)->where('normalized_name', $normalized)->exists();

        if ($name !== null && $nameFree) {
            $company->name = $name;
            $company->normalized_name = $normalized;
        }

        $company->save();

        return $company;
    }

    private function remember(string $eventId, string $personnelId, CarbonImmutable $occurredAt, string $outcome): void
    {
        DB::table('hr_inbox_messages')->insert([
            'event_id' => $eventId,
            'personnel_id' => $personnelId,
            'occurred_at' => $occurredAt->format('Y-m-d H:i:s.u'),
            'outcome' => $outcome,
            'processed_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(?string $payload): array
    {
        try {
            $envelope = json_decode((string) $payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw InvalidPersonnelMessageException::because('Mesaj geçerli JSON değil.');
        }

        if (! is_array($envelope)) {
            throw InvalidPersonnelMessageException::because('Mesaj bir JSON nesnesi değil.');
        }

        return $envelope;
    }

    /**
     * Instants (ISO 8601 UTC) in the app's time zone, like every other stored
     * time; plain dates ("yyyy-MM-dd") as that calendar day, never shifted.
     */
    private function date(mixed $value, bool $withTime = false): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return $withTime
                ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone'))
                : (CarbonImmutable::createFromFormat('!Y-m-d', substr(trim($value), 0, 10), config('app.timezone')) ?: null);
        } catch (Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * The headers as plain strings (Kafka gives them as bytes/arrays).
     *
     * @param  array<string, mixed>|null  $headers
     * @return array<string, string>
     */
    public static function headers(?array $headers): array
    {
        return collect($headers ?? [])
            ->map(fn (mixed $value): string => is_array($value) ? (string) Arr::first($value) : (string) $value)
            ->all();
    }
}

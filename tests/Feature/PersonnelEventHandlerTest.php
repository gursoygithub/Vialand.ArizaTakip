<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\UserStatusEnum;
use App\Exceptions\InvalidPersonnelMessageException;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\PersonnelEventHandler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GYS.HR personnel feed (hr.personnel.changed.v1): the QA scenarios of the
 * HR consumer guide (§8) against the message handler.
 */
class PersonnelEventHandlerTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '0b8f6a3e-1d2c-4e5f-9a8b-7c6d5e4f3a21';

    private const PERSON = '3a9d1f2e-7b6c-4d5e-8f9a-0b1c2d3e4f50';

    private const VIALAND = 'b5e93a27-6c48-4d1f-8a02-7f3c9d1e6b58';

    private PersonnelEventHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00'));
        config(['hr.kafka.tenant_id' => self::TENANT]);
        $this->handler = app(PersonnelEventHandler::class);
    }

    /**
     * The example message of the HR guide (§4.4), with overrides.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $envelope
     */
    private function message(array $data = [], array $envelope = []): string
    {
        return json_encode(array_merge([
            'eventId' => (string) Str::uuid(),
            'eventType' => 'hr.personnel.changed.v1',
            'schemaVersion' => 1,
            'occurredAt' => '2026-12-01T08:30:00Z',
            'tenantId' => self::TENANT,
            'companyId' => self::VIALAND,
            'data' => array_merge([
                'personnelId' => self::PERSON,
                'userId' => '9c8b7a6d-5e4f-4a3b-2c1d-0e9f8a7b6c5d',
                'registrationNumber' => 'P-000123',
                'isActive' => true,
                'firstName' => 'Mehmet',
                'lastName' => 'Kaya',
                'occupation' => 'Bakım Onarım',
                'mobileNumber' => null,
                'email' => 'mehmet.kaya@example.com',
                'companyId' => self::VIALAND,
                'companyName' => 'Vialand Eğlence Hizmetleri A.Ş.',
                'jobTitle' => 'İşçi',
                'department' => 'Teknik İşler',
                'startDate' => '2025-06-15',
                'exitDate' => null,
                'employments' => [[
                    'employmentId' => '1f2e3d4c-5b6a-4978-8695-a4b3c2d1e0f9',
                    'companyId' => self::VIALAND,
                    'companyName' => 'Vialand Eğlence Hizmetleri A.Ş.',
                    'isMainRegistry' => true,
                    'status' => 'Active',
                    'startDate' => '2025-06-15',
                    'exitDate' => null,
                    'mealProvision' => 'None',
                ]],
                'organizationAssignments' => [[
                    'organizationNodeId' => '7a6b5c4d-3e2f-4a1b-9c8d-7e6f5a4b3c2d',
                    'organizationNodeName' => 'Teknik İşler',
                    'roleName' => 'Teknisyen',
                    'isPrimary' => true,
                ]],
            ], $data),
        ], $envelope));
    }

    private function person(): Employee
    {
        return Employee::query()->where('personnel_id', self::PERSON)->firstOrFail();
    }

    public function test_a_new_person_is_created_from_the_snapshot_without_any_tc(): void
    {
        $this->assertSame(PersonnelEventHandler::PROCESSED, $this->handler->handle($this->message()));

        $person = $this->person();
        $this->assertSame('Mehmet Kaya', $person->name);
        $this->assertSame('mehmet.kaya@example.com', $person->email);
        $this->assertSame('9c8b7a6d-5e4f-4a3b-2c1d-0e9f8a7b6c5d', $person->keycloak_sub);
        $this->assertSame('P-000123', $person->registration_number);
        $this->assertSame('Teknik İşler', $person->department);
        $this->assertSame(ActiveStatusEnum::ACTIVE, $person->status);
        $this->assertNull($person->tc_no);
        $this->assertSame(self::VIALAND, $person->company->external_id);
        $this->assertSame('Vialand Eğlence Hizmetleri A.Ş.', $person->company->name);
        $this->assertCount(1, $person->employments);
        $this->assertSame('Teknisyen', $person->organization_assignments[0]['roleName']);
    }

    public function test_the_same_event_twice_is_processed_once(): void
    {
        $message = $this->message();

        $this->assertSame(PersonnelEventHandler::PROCESSED, $this->handler->handle($message));
        $this->person()->update(['name' => 'Elle değişti']);
        $this->assertSame(PersonnelEventHandler::DUPLICATE, $this->handler->handle($message));

        $this->assertSame('Elle değişti', $this->person()->name);
        $this->assertSame(1, Employee::query()->count());
    }

    public function test_an_older_event_arriving_late_changes_nothing(): void
    {
        $this->handler->handle($this->message(['jobTitle' => 'Usta'], ['occurredAt' => '2026-12-01T09:00:00.500Z']));

        $outcome = $this->handler->handle($this->message(['jobTitle' => 'Çırak'], ['occurredAt' => '2026-12-01T09:00:00.200Z']));

        $this->assertSame(PersonnelEventHandler::STALE, $outcome);
        $this->assertSame('Usta', $this->person()->title);
    }

    public function test_a_second_employment_replaces_the_local_list(): void
    {
        $this->handler->handle($this->message());
        $second = ['employmentId' => (string) Str::uuid(), 'companyId' => 'c0ffee00-0000-4000-8000-000000000001', 'companyName' => 'Blackgreen A.Ş.', 'isMainRegistry' => false, 'status' => 'Active'];

        $this->handler->handle($this->message(['employments' => [json_decode($this->message(), true)['data']['employments'][0], $second]], ['occurredAt' => '2026-12-01T10:00:00Z']));
        $this->assertCount(2, $this->person()->employments);
        $this->assertTrue(Company::query()->where('external_id', 'c0ffee00-0000-4000-8000-000000000001')->exists());

        $this->handler->handle($this->message(['employments' => [$second]], ['occurredAt' => '2026-12-01T11:00:00Z']));
        $this->assertCount(1, $this->person()->employments, 'missing employments are gone');
    }

    public function test_a_person_past_the_exit_date_is_inactive_and_works_through_the_exit_day(): void
    {
        $this->handler->handle($this->message(['exitDate' => '2026-12-02']));
        $this->assertSame(ActiveStatusEnum::ACTIVE, $this->person()->status, 'the exit date is the last working day');
        $this->assertSame('2026-12-02', $this->person()->exit_date->toDateString());

        $this->handler->handle($this->message(['exitDate' => '2026-12-01'], ['occurredAt' => '2026-12-01T12:00:00Z']));
        $this->assertSame(ActiveStatusEnum::INACTIVE, $this->person()->status);

        $this->handler->handle($this->message(['isActive' => false, 'exitDate' => null], ['occurredAt' => '2026-12-01T13:00:00Z']));
        $this->assertSame(ActiveStatusEnum::INACTIVE, $this->person()->status);
    }

    public function test_user_id_arriving_later_links_the_keycloak_account(): void
    {
        $account = User::factory()->create(['username' => 'mkaya', 'email' => 'baska@example.com', 'status' => UserStatusEnum::ACTIVE]);
        $account->keycloak_sub = '9c8b7a6d-5e4f-4a3b-2c1d-0e9f8a7b6c5d';
        $account->save();

        $this->handler->handle($this->message(['userId' => null]));
        $this->assertNull($account->fresh()->employee);

        $this->handler->handle($this->message([], ['occurredAt' => '2026-12-01T10:00:00Z']));
        $this->assertSame($this->person()->id, $account->fresh()->employee->id);
        $this->assertSame($account->id, $this->person()->panelUser()->id);
    }

    public function test_unknown_fields_and_enum_values_are_fine(): void
    {
        $outcome = $this->handler->handle($this->message(['bloodType' => 'Gizli', 'maritalStatus' => 'YeniBirDeger', 'employments' => [['companyId' => self::VIALAND, 'status' => 'Suspended', 'yeniAlan' => 1]]], ['schemaVersion' => 1, 'yeniZarfAlani' => true]));

        $this->assertSame(PersonnelEventHandler::PROCESSED, $outcome);
    }

    public function test_broken_messages_are_rejected_as_invalid(): void
    {
        foreach (['{bozuk', '"metin"', $this->message(['personnelId' => 'kimlik-degil']), $this->message([], ['eventId' => null])] as $payload) {
            try {
                $this->handler->handle($payload);
                $this->fail('expected an invalid message');
            } catch (InvalidPersonnelMessageException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_another_tenant_or_event_type_is_ignored(): void
    {
        $this->assertSame(PersonnelEventHandler::IGNORED, $this->handler->handle($this->message([], ['tenantId' => (string) Str::uuid()])));
        $this->assertSame(PersonnelEventHandler::IGNORED, $this->handler->handle($this->message([], ['eventType' => 'hr.employment.changed.v1'])));

        $this->assertSame(0, Employee::query()->count());
        $this->assertSame(0, DB::table('hr_inbox_messages')->count());
    }

    public function test_newer_schema_is_processed_with_a_warning_and_no_personal_data_is_logged(): void
    {
        Log::spy();

        $this->handler->handle($this->message([], ['schemaVersion' => 2]));

        $this->assertSame('Mehmet Kaya', $this->person()->name);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => array_keys($context) === ['event_id', 'schema_version'])->once();
    }

    public function test_the_tc_is_read_from_the_configured_field_and_kept_when_missing(): void
    {
        $this->handler->handle($this->message(['identityNumber' => '12345678901']));
        $this->assertNull($this->person()->tc_no, 'no field configured: no TC');

        config(['hr.kafka.tc_field' => 'identityNumber']);
        $this->handler->handle($this->message(['identityNumber' => '12345678901'], ['occurredAt' => '2026-12-01T10:00:00Z']));
        $this->assertSame('12345678901', $this->person()->tc_no);

        $this->handler->handle($this->message(['identityNumber' => null], ['occurredAt' => '2026-12-01T11:00:00Z']));
        $this->assertSame('12345678901', $this->person()->tc_no, 'kept when HR sends none');

        $this->handler->handle($this->message(['identityNumber' => 'A123'], ['occurredAt' => '2026-12-01T12:00:00Z']));
        $this->assertSame('12345678901', $this->person()->tc_no, 'an invalid value never replaces it');
    }

    public function test_an_email_entered_in_the_panel_survives_an_empty_one_from_hr(): void
    {
        $this->handler->handle($this->message(['email' => null]));
        $this->person()->update(['email' => 'elle@example.com']);

        $this->handler->handle($this->message(['email' => null], ['occurredAt' => '2026-12-01T10:00:00Z']));

        $this->assertSame('elle@example.com', $this->person()->email);
    }

    public function test_an_existing_company_is_matched_by_name_and_takes_the_hr_id(): void
    {
        $company = Company::create(['name' => 'Vialand Eğlence Hizmetleri A.Ş.', 'normalized_name' => strtoupper('Vialand Eğlence Hizmetleri A.Ş.'), 'status' => ActiveStatusEnum::ACTIVE, 'created_by' => 1]);

        $this->handler->handle($this->message());

        $this->assertSame(self::VIALAND, $company->fresh()->external_id);
        $this->assertSame($company->id, $this->person()->company_id);
        $this->assertSame(1, Company::query()->count());
    }
}

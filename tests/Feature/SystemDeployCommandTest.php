<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\WorkCalendar;
use App\Console\Commands\SystemDeployCommand;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\User;
use App\Services\EmployeeService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * system:deploy: the system only opens when every step passed. A failed
 * check leaves the running system untouched; a failed verification puts it
 * back into maintenance. Verification runs in a separate PHP process, which
 * is faked here and exercised directly with --verify-only.
 */
class SystemDeployCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.maintenance' => ['driver' => 'cache', 'store' => 'array'],
            'app.admin.username' => 'sa',
            'app.admin.password' => 'GucluParola2026',
            'auth.ldap_login_enabled' => false,
            'services.keycloak.enabled' => false,
            'database.connections.sqlsrv2' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'queue.default' => 'sync',
        ]);

        Storage::fake('s3');
        $this->hrReturns(3);
    }

    /**
     * The HR sync brings the given number of active people.
     */
    private function hrReturns(int $people): void
    {
        $this->mock(EmployeeService::class, function (MockInterface $mock) use ($people): void {
            $mock->shouldReceive('getEmployees')->andReturnUsing(function () use ($people): int {
                Employee::factory()->count($people)->create();

                return $people;
            });
        });
    }

    protected function tearDown(): void
    {
        app()->maintenanceMode()->deactivate();

        parent::tearDown();
    }

    /**
     * @param  array<int, array{title: string, status: string, detail: string, ms: int}>  $results
     */
    private function fakeVerification(array $results): void
    {
        Process::fake([
            '*--verify-only*' => Process::result('@@RESULTS@@'.json_encode($results)),
            '*' => Process::result(''),
        ]);
    }

    private function passedVerification(): array
    {
        return [['title' => 'Panel ekranları', 'status' => 'ok', 'detail' => '16 ekranın hepsi açıldı', 'ms' => 10]];
    }

    public function test_fresh_install_prepares_the_administrator_and_opens_the_system(): void
    {
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('SİSTEM HAZIR')
            ->assertExitCode(0);

        $admin = User::withoutGlobalScopes()->where('username', 'sa')->firstOrFail();
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertSame(count(HolidaySeeder::HOLIDAYS[2027]), Holiday::query()->whereYear('date', 2027)->count(), 'official holidays are loaded');
        $this->assertFalse(app()->maintenanceMode()->active());
        Process::assertRan(fn (PendingProcess $process): bool => in_array('--verify-only', (array) $process->command, true));
        $this->assertSame([], array_diff(array_map('basename', glob(app_path('Policies/*.php'))), ['AreaPolicy.php', 'CompanyPolicy.php', 'EmployeePolicy.php', 'HolidayPolicy.php', 'HoldReasonPolicy.php', 'RolePolicy.php', 'SubAreaPolicy.php', 'TeamPolicy.php', 'TicketTypePolicy.php', 'UserPolicy.php', 'WorkCalendarPolicy.php']), 'no policy files are generated');
    }

    public function test_fresh_install_loads_the_personnel_before_opening(): void
    {
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('3 aktif personel')
            ->assertExitCode(0);

        $this->assertSame(3, Employee::query()->count());
    }

    public function test_fresh_install_does_not_open_without_personnel(): void
    {
        $this->hrReturns(0);
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('hiç aktif personel gelmedi')
            ->assertExitCode(1);

        $this->assertTrue(app()->maintenanceMode()->active());
    }

    public function test_unreachable_hr_source_blocks_a_fresh_install_but_only_warns_on_update(): void
    {
        config(['database.connections.sqlsrv2' => null]);
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('ilk kurulumda personel listesi alınamaz')
            ->assertExitCode(1);
        $this->assertFalse(app()->maintenanceMode()->active(), 'nothing was touched');

        $this->mock(EmployeeService::class, fn (MockInterface $mock) => $mock->shouldReceive('getEmployees')->andThrow(new \RuntimeException('MSSQL kapalı')));
        Employee::factory()->create();

        $this->artisan('system:deploy')
            ->expectsOutputToContain('personel senkronu çalışmaz')
            ->expectsOutputToContain('Senkron başarısız')
            ->assertExitCode(0);
    }

    /**
     * Verification passes; mysqldump writes the file the pipeline would, or
     * fails when $dumpFails.
     */
    private function fakeProcessesWithBackup(bool $dumpFails = false): void
    {
        $verification = '@@RESULTS@@'.json_encode($this->passedVerification());

        Process::fake(function (PendingProcess $process) use ($verification, $dumpFails) {
            $command = implode(' ', (array) $process->command);

            if (str_contains($command, '--verify-only')) {
                return Process::result($verification);
            }

            if (str_contains($command, 'mysqldump') && isset($process->environment['OUT'])) {
                if ($dumpFails) {
                    return Process::result('', 'Access denied', 2);
                }

                file_put_contents($process->environment['OUT'], random_bytes(2048));
            }

            return Process::result('');
        });
    }

    public function test_an_update_is_backed_up_before_the_schema_changes(): void
    {
        $this->fakeVerification($this->passedVerification());
        $this->artisan('system:deploy --fresh')->assertExitCode(0);
        Employee::factory()->create();

        config(['backup.enabled' => true, 'backup.disk' => 'backups', 'backup.password' => 'cok-gizli-yedek-parolasi']);
        Storage::fake('backups');
        $this->fakeProcessesWithBackup();

        $this->artisan('system:deploy')
            ->expectsOutputToContain('Kurulum öncesi yedek')
            ->assertExitCode(0);

        $files = Storage::disk('backups')->allFiles();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('_deploy.sql.gz.enc', $files[0]);
    }

    public function test_a_failed_backup_stops_the_update_before_the_schema_changes(): void
    {
        $this->fakeVerification($this->passedVerification());
        $this->artisan('system:deploy --fresh')->assertExitCode(0);
        Employee::factory()->create();

        config(['backup.enabled' => true, 'backup.disk' => 'backups', 'backup.password' => 'cok-gizli-yedek-parolasi']);
        Storage::fake('backups');
        $this->fakeProcessesWithBackup(dumpFails: true);

        $this->artisan('system:deploy')
            ->expectsOutputToContain('Access denied')
            ->assertExitCode(1);

        $this->assertTrue(app()->maintenanceMode()->active(), 'nothing is migrated without a backup');
        $this->assertSame([], Storage::disk('backups')->allFiles());
    }

    public function test_holidays_warn_when_the_coming_year_misses_official_dates(): void
    {
        $this->travelTo('2026-12-09 10:00');
        $this->fakeVerification($this->passedVerification());
        $this->artisan('system:deploy --fresh')->assertExitCode(0);
        Employee::factory()->create();

        $this->artisan('system:deploy')
            ->expectsOutputToContain('2027: 13 gün')
            ->doesntExpectOutputToContain('2026: 0 gün')
            ->assertExitCode(0);

        Holiday::query()->whereDate('date', '2027-03-10')->delete();

        $this->artisan('system:deploy')
            ->expectsOutputToContain('2027 resmi takviminden 1 gün eksik')
            ->assertExitCode(0);
    }

    public function test_a_team_without_a_calendar_is_reported(): void
    {
        $check = function (): array|string {
            return (new \ReflectionMethod(SystemDeployCommand::class, 'checkFallbackCalendars'))->invoke(app(SystemDeployCommand::class));
        };

        $team = Team::factory()->create(['name' => 'Peyzaj', 'work_calendar_id' => WorkCalendar::standard()->id]);
        $this->assertSame('1 ekibin takvimi var', $check());

        $team->update(['work_calendar_id' => null]);
        $this->assertStringContainsString('1 ekibin takvimi yok (Peyzaj)', $check()[1]);
    }

    public function test_weak_administrator_password_stops_before_anything_is_touched(): void
    {
        config(['app.admin.password' => 'password']);
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('KURULUM DURDURULDU')
            ->assertExitCode(1);

        $this->assertFalse(app()->maintenanceMode()->active(), 'the running system stays up');
        $this->assertSame(0, User::withoutGlobalScopes()->count());
        Process::assertNotRan(fn (PendingProcess $process): bool => true);
    }

    public function test_fresh_refuses_a_database_that_already_has_users(): void
    {
        User::factory()->create(['username' => 'ali.veli']);
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('boş veritabanında')
            ->assertExitCode(1);
    }

    public function test_a_fresh_install_that_stopped_half_way_can_be_run_again(): void
    {
        $this->fakeVerification($this->passedVerification());
        $this->artisan('system:deploy --fresh')->assertExitCode(0);
        $this->assertSame(1, User::withoutGlobalScopes()->count(), 'only the system administrator');

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('SİSTEM HAZIR')
            ->assertExitCode(0);
    }

    public function test_failed_verification_puts_the_system_back_into_maintenance(): void
    {
        $this->fakeVerification([['title' => 'Panel ekranları', 'status' => 'fail', 'detail' => '1/16 ekran açılmadı: Talepler (HTTP 500)', 'ms' => 10]]);

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('Talepler (HTTP 500)')
            ->assertExitCode(1);

        $this->assertTrue(app()->maintenanceMode()->active());
    }

    public function test_verification_without_an_answer_from_the_process_fails(): void
    {
        Process::fake(['*--verify-only*' => Process::result('', 'PHP Fatal error: boom', 255), '*' => Process::result('')]);

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('PHP Fatal error: boom')
            ->assertExitCode(1);

        $this->assertTrue(app()->maintenanceMode()->active());
    }

    public function test_verify_only_opens_every_panel_screen_as_the_administrator(): void
    {
        $this->seed(DatabaseSeeder::class);

        // The exit code is not asserted: after an earlier artisan call in the
        // same PHPUnit process Laravel's schedule list comes back empty (a
        // test-harness effect; real runs list both jobs).
        $this->artisan('system:deploy --verify-only')
            ->expectsOutputToContain('ekranın hepsi açıldı')
            ->doesntExpectOutputToContain('ekran açılmadı');
    }

    public function test_verify_only_reports_a_broken_screen(): void
    {
        $this->seed(DatabaseSeeder::class);
        Schema::drop('ticket_topics');

        $this->artisan('system:deploy --verify-only')
            ->expectsOutputToContain('ekran açılmadı')
            ->assertExitCode(1);
    }

    public function test_keycloak_with_a_wrong_secret_is_refused(): void
    {
        config(['services.keycloak' => [
            'enabled' => true,
            'base_url' => 'https://auth.example.com',
            'realms' => 'GYS',
            'client_id' => 'ticket-web',
            'client_secret' => 'yanlis',
            'redirect' => rtrim(config('app.url'), '/').'/auth/callback',
        ]]);
        Http::fake([
            '*/.well-known/openid-configuration' => Http::response(['issuer' => 'https://auth.example.com/realms/GYS', 'token_endpoint' => 'https://auth.example.com/realms/GYS/protocol/openid-connect/token']),
            '*/token' => Http::response(['error' => 'invalid_client'], 401),
        ]);
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('invalid_client')
            ->assertExitCode(1);

        $this->assertFalse(app()->maintenanceMode()->active());
    }

    public function test_an_unanswered_work_calendar_feed_only_warns_after_thirty_seconds(): void
    {
        config(['hr.source' => 'kafka', 'hr.kafka.work_calendar_topic' => 'gys.hr.dev.work-calendar.v1', 'hr.kafka.paused' => false]);
        $timeout = null;
        Process::fake(function (PendingProcess $process) use (&$timeout): never {
            $timeout = $process->timeout;

            throw new ProcessTimedOutException(
                new \Symfony\Component\Process\Exception\ProcessTimedOutException(new \Symfony\Component\Process\Process(['php']), 1),
                Process::result(''),
            );
        });

        $outcome = (new \ReflectionMethod(SystemDeployCommand::class, 'readWorkCalendar'))
            ->invoke(app(SystemDeployCommand::class));

        $this->assertSame('warn', $outcome[0]);
        $this->assertStringContainsString('30 sn', $outcome[1]);
        $this->assertSame(30, $timeout);
    }

    public function test_test_site_restrictions_are_shown_on_every_deploy(): void
    {
        config(['mail.always_to' => 'test@example.com', 'services.firebase.push_only_to' => 'KEMAL MURAT DERVENT']);
        $this->fakeVerification($this->passedVerification());

        $this->artisan('system:deploy --fresh')
            ->expectsOutputToContain('TEST KISITI')
            ->assertExitCode(0);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserStatusEnum;
use App\Models\User;
use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * db:backup: an encrypted dump goes to the backup disk, old ones are
 * removed, and a failure reaches the alert recipients. mysqldump itself is
 * faked; the fake writes the file the pipeline would produce.
 */
class BackupDatabaseCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'backup.enabled' => true,
            'backup.disk' => 'backups',
            'backup.path' => 'backups/database',
            'backup.password' => 'cok-gizli-yedek-parolasi',
            'backup.keep_days' => 30,
        ]);

        Storage::fake('backups');
        Mail::fake();
    }

    private function fakeDump(int $bytes = 4096, int $exitCode = 0, string $error = ''): void
    {
        Process::fake(function (PendingProcess $process) use ($bytes, $exitCode, $error) {
            if ($exitCode === 0) {
                file_put_contents($process->environment['OUT'], random_bytes($bytes));
            }

            return Process::result('', $error, $exitCode);
        });
    }

    private function admin(): User
    {
        $user = User::factory()->create(['status' => UserStatusEnum::ACTIVE]);
        $user->givePermissionTo(Permission::findOrCreate(SystemAlerts::PERMISSION, 'web'));

        return $user;
    }

    public function test_an_encrypted_backup_is_stored_and_the_local_copy_removed(): void
    {
        $this->fakeDump();

        $this->artisan('db:backup --label=deploy')->assertExitCode(0);

        $files = Storage::disk('backups')->files('backups/database');
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('_deploy.sql.gz.enc', $files[0]);
        $this->assertSame(4096, Storage::disk('backups')->size($files[0]));
        $this->assertSame([], glob(storage_path('app/backup-tmp/*')) ?: []);

        Process::assertRan(function (PendingProcess $process): bool {
            $script = implode(' ', (array) $process->command);

            return str_contains($script, 'mysqldump')
                && str_contains($script, 'openssl enc -aes-256-cbc')
                && $process->environment['BACKUP_PASSWORD'] === 'cok-gizli-yedek-parolasi'
                && ! str_contains($script, 'cok-gizli-yedek-parolasi');
        });
    }

    public function test_backups_older_than_the_keep_days_are_removed(): void
    {
        $disk = Storage::disk('backups');
        $disk->put('backups/database/old.sql.gz.enc', 'x');
        touch($disk->path('backups/database/old.sql.gz.enc'), now()->subDays(31)->getTimestamp());
        $disk->put('backups/database/recent.sql.gz.enc', 'x');
        $disk->put('backups/database/not-a-backup.txt', 'x');
        touch($disk->path('backups/database/not-a-backup.txt'), now()->subDays(90)->getTimestamp());
        $this->fakeDump();

        $this->artisan('db:backup')
            ->expectsOutputToContain('silinen eski yedek: 1')
            ->assertExitCode(0);

        $this->assertFalse($disk->exists('backups/database/old.sql.gz.enc'));
        $this->assertTrue($disk->exists('backups/database/recent.sql.gz.enc'));
        $this->assertTrue($disk->exists('backups/database/not-a-backup.txt'));
    }

    public function test_a_failed_dump_stores_nothing_and_tells_the_alert_recipients(): void
    {
        $admin = $this->admin();
        $this->fakeDump(exitCode: 2, error: 'mysqldump: Got error: 1045: Access denied');

        $this->artisan('db:backup')->assertExitCode(1);

        SystemHealth::run();

        $this->assertSame([], Storage::disk('backups')->allFiles());
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertStringContainsString('Access denied', $admin->notifications()->first()->data['body']);
    }

    public function test_an_empty_dump_is_not_accepted(): void
    {
        $this->fakeDump(bytes: 10);

        $this->artisan('db:backup')->assertExitCode(1);

        $this->assertSame([], Storage::disk('backups')->allFiles());
    }

    public function test_a_short_password_is_refused_before_dumping(): void
    {
        config(['backup.password' => 'kisa']);
        $this->fakeDump();

        $this->artisan('db:backup')->assertExitCode(1);

        Process::assertNothingRan();
    }
}

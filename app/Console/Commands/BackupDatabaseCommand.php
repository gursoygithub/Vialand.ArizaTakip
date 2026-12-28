<?php

namespace App\Console\Commands;

use App\Enums\SystemCheckEnum;
use App\Services\SystemHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Encrypted database backup to the backup disk (config/backup.php), then
 * backups older than keep_days are removed. Daily from the scheduler and
 * before every system:deploy migration. The result goes to
 * App\Services\SystemHealth, which tells the system alert recipients.
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'db:backup {--label=daily : Dosya adına eklenen etiket (ör. deploy)}';

    protected $description = 'Veritabanını şifreli yedekler ve eski yedekleri temizler';

    public function handle(): int
    {
        try {
            [$path, $bytes] = $this->backup();
            $removed = $this->prune();
        } catch (Throwable $exception) {
            Log::error('Veritabanı yedeği alınamadı.', ['error' => $exception->getMessage()]);
            SystemHealth::failed(SystemCheckEnum::Backup, $exception);
            $this->components->error('Yedek alınamadı: '.$exception->getMessage());

            return self::FAILURE;
        }

        SystemHealth::succeeded(SystemCheckEnum::Backup);
        $this->components->info($path.' · '.number_format($bytes / 1048576, 1).' MB · silinen eski yedek: '.$removed);

        return self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function backup(): array
    {
        $password = (string) config('backup.password');

        if (Str::length($password) < (int) config('backup.min_password_length')) {
            throw new RuntimeException('BACKUP_PASSWORD en az '.config('backup.min_password_length').' karakter olmalı.');
        }

        $connection = config('database.connections.'.config('database.default'));
        $label = Str::slug((string) $this->option('label')) ?: 'daily';
        $name = now()->format('Y-m-d_His').'_'.$label.'.sql.gz.enc';
        $local = storage_path('app/backup-tmp/'.$name);
        File::ensureDirectoryExists(dirname($local));

        try {
            $result = Process::timeout(3600)
                ->env([
                    'MYSQL_PWD' => (string) ($connection['password'] ?? ''),
                    'BACKUP_PASSWORD' => $password,
                    'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'),
                    'DB_PORT' => (string) ($connection['port'] ?? '3306'),
                    'DB_USER' => (string) ($connection['username'] ?? ''),
                    'DB_NAME' => (string) ($connection['database'] ?? ''),
                    'OUT' => $local,
                ])
                ->run(['bash', '-o', 'pipefail', '-c', 'mysqldump --single-transaction --quick --routines --triggers --no-tablespaces --column-statistics=0'
                    .' -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "$DB_NAME"'
                    .' | gzip | openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:BACKUP_PASSWORD > "$OUT"']);

            if (! $result->successful()) {
                throw new RuntimeException(Str::limit(trim($result->errorOutput()) ?: 'mysqldump başarısız (çıkış kodu '.$result->exitCode().')', 300));
            }

            $bytes = File::exists($local) ? File::size($local) : 0;

            if ($bytes < 1024) {
                throw new RuntimeException("Yedek dosyası boş ya da çok küçük ({$bytes} bayt).");
            }

            $disk = Storage::disk(config('backup.disk'));
            $target = trim((string) config('backup.path'), '/').'/'.$name;
            $stream = fopen($local, 'rb');

            try {
                $written = $disk->writeStream($target, $stream, ['visibility' => 'private']);
            } finally {
                is_resource($stream) && fclose($stream);
            }

            if (! $written || $disk->size($target) !== $bytes) {
                throw new RuntimeException('Yedek depoya yazılamadı ya da boyutu tutmuyor ('.$target.').');
            }

            return [$target, $bytes];
        } finally {
            File::delete($local);
        }
    }

    private function prune(): int
    {
        $disk = Storage::disk(config('backup.disk'));
        $cutoff = now()->subDays(max(1, (int) config('backup.keep_days')))->getTimestamp();
        $removed = 0;

        foreach ($disk->files(trim((string) config('backup.path'), '/')) as $file) {
            if (str_ends_with($file, '.sql.gz.enc') && $disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $removed++;
            }
        }

        return $removed;
    }
}

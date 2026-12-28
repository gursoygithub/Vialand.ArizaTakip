<?php

namespace App\Console\Commands;

use App\Enums\ActiveStatusEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\RoleResource;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\Holiday;
use App\Models\Team;
use App\Models\TicketType;
use App\Models\User;
use App\Services\AccountAccess;
use App\Services\ApprovalService;
use App\Services\EmployeeService;
use App\Services\FcmService;
use App\Services\GysPushPublisher;
use App\Services\LeaverService;
use App\Settings\GeneralSettings;
use App\Support\CompanyEmail;
use App\Support\DiskSpace;
use App\Support\HrKafka;
use App\Support\SystemAlerts;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HolidaySeeder;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LdapRecord\Container;
use RdKafka\KafkaConsumer;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Installs or updates the system and proves it works before letting anyone
 * in. Three phases:
 *
 *  1. Checks, while the running system stays up: environment, PHP, disk,
 *     database, administrator, file storage, login methods, mail, HR source.
 *     Any failure stops here and nothing is touched.
 *  2. Install, in maintenance mode: migrations, roles and permissions,
 *     administrator, settings, queue, caches.
 *  3. Verification after opening: health, login page, every panel screen as
 *     the administrator, scheduled jobs, queue workers. A failure puts the
 *     system back into maintenance mode.
 *
 * Exit code 0 only when every step passed (warnings allowed).
 */
class SystemDeployCommand extends Command
{
    protected $signature = 'system:deploy
        {--fresh : İlk kurulum: yalnızca boş bir veritabanında çalışır}
        {--verify-only : İç kullanım: doğrulama adımlarını ayrı bir süreçte çalıştırıp JSON döner}';

    protected $description = 'Sistemi kurar/günceller, her adımı doğrular; bir adım bile başarısızsa sistemi açmaz';

    private const WIDTH = 72;

    private const OK = 'ok';

    private const WARN = 'warn';

    private const SKIP = 'skip';

    private const FAIL = 'fail';

    /** How long the deploy waits for the work calendar feed. */
    private const WORK_CALENDAR_SECONDS = 30;

    private const WEAK_PASSWORDS = ['password', 'password123', 'admin', 'admin123', '123456789012', 'qwerty123456', 'sa'];

    /** @var array<int, array{phase: string, title: string, status: string, detail: string, ms: int}> */
    private array $results = [];

    private string $phase = '';

    private ?User $admin = null;

    private bool $fresh = false;

    /** @var array<int, string> */
    private array $policiesBefore = [];

    public function handle(HttpKernel $kernel): int
    {
        if ($this->option('verify-only')) {
            return $this->verifyOnly($kernel);
        }

        $fresh = $this->fresh = (bool) $this->option('fresh');
        $this->banner($fresh);

        // ── 1. Checks: the running system is not touched ────────────────
        $this->phase(1, 'Ön kontroller', 'Sistem açıkken yapılır; bir sorun varsa hiçbir şeye dokunulmaz.');

        $checks = [
            'Ortam ayarları' => fn () => $this->checkEnvironment(),
            'PHP ve eklentiler' => fn () => $this->checkPhp(),
            'Yazma izinleri' => fn () => $this->checkWritable(),
            'Disk alanı' => fn () => $this->checkDisk(),
            'Veritabanı bağlantısı' => fn () => $this->checkDatabase(),
            'Kurulum durumu' => fn () => $this->checkInstallState($fresh),
            'Sistem yöneticisi (SA)' => fn () => $this->checkAdminCredentials(),
            'Dosya deposu (S3)' => fn () => $this->checkFileStorage(),
            'Giriş: LDAP' => fn () => $this->checkLdap(),
            'Giriş: Keycloak' => fn () => $this->checkKeycloak(),
            'E-posta' => fn () => $this->checkMail(),
            'İK veri kaynağı' => fn () => $this->checkHrSource(),
            'Veritabanı yedeği' => fn () => $this->checkBackup(),
        ];

        if (! $this->runSteps($checks)) {
            return $this->finish(false, 'Ön kontroller geçmedi. Çalışan sisteme dokunulmadı.');
        }

        // ── 2. Install, in maintenance mode ─────────────────────────────
        $this->phase(2, 'Kurulum', 'Bakım modunda yapılır; kullanıcılar bu sırada bakım sayfası görür.');

        $install = [
            'Bakım moduna alma' => fn () => $this->maintenance(true),
            'Kurulum öncesi yedek' => fn () => $this->backupBeforeInstall(),
            'Veritabanı şeması' => fn () => $this->migrate(),
            'Roller, yetkiler ve SA' => fn () => $this->seedAccess(),
            'Resmi tatiller' => fn () => $this->checkHolidays(),
            'Sistem uyarı alıcıları' => fn () => $this->checkAlertRecipients(),
            'Onay yetkilileri' => fn () => $this->checkApprovers(),
            'Personel verisi (İK)' => fn () => $this->syncPersonnel(),
            'Ayrılan personelin erişimi' => fn () => $this->checkLeaverAccess(),
            'Organizasyon (İK)' => fn () => $this->syncOrgUnits(),
            'Çalışma takvimi (İK)' => fn () => $this->readWorkCalendar(),
            'Yedek takvimler' => fn () => $this->checkFallbackCalendars(),
            'Sistem ayarları' => fn () => $this->checkSettings(),
            'Mobil bildirim (push)' => fn () => $this->checkMobilePush(),
            'Kuyruk' => fn () => $this->checkQueue(),
            'Önbellekler' => fn () => $this->cache(),
            'İşleyicilere yeni kod' => fn () => $this->restartWorkers(),
        ];

        if (! $this->runSteps($install)) {
            return $this->finish(false, 'Kurulum tamamlanamadı. Sistem bakım modunda bırakıldı.');
        }

        $this->runSteps(['Bakım modundan çıkış' => fn () => $this->maintenance(false)]);

        // ── 3. Verification: prove it really works ──────────────────────
        $this->phase(3, 'Doğrulama', 'Sistem açıldı; ekranlar yönetici gözüyle tek tek açılıyor.');

        if (! $this->runVerificationProcess()) {
            $this->maintenance(true);

            return $this->finish(false, 'Doğrulama başarısız. Sistem yeniden bakım moduna alındı.');
        }

        return $this->finish(true);
    }

    /**
     * The verification steps, run in a fresh PHP process so they see the
     * system exactly as a real request will: with the new code and the
     * caches just built.
     *
     * @return array<string, Closure>
     */
    private function verificationSteps(HttpKernel $kernel): array
    {
        return [
            'Sağlık kontrolü (/up)' => fn () => $this->smokeHealth($kernel),
            'Giriş sayfası' => fn () => $this->smokeLogin($kernel),
            'Panel ekranları' => fn () => $this->smokePanel($kernel),
            'Zamanlanmış görevler' => fn () => $this->checkSchedule(),
            'Arka plan işleri' => fn () => $this->checkWorkers(),
        ];
    }

    private function verifyOnly(HttpKernel $kernel): int
    {
        $results = [];

        foreach ($this->verificationSteps($kernel) as $title => $step) {
            $result = $this->runStep($title, $step);
            $results[] = $result;

            if ($result['status'] === self::FAIL) {
                break;
            }
        }

        $this->output->writeln('@@RESULTS@@'.json_encode($results, JSON_UNESCAPED_UNICODE));

        return collect($results)->contains('status', self::FAIL) ? self::FAILURE : self::SUCCESS;
    }

    private function runVerificationProcess(): bool
    {
        $started = hrtime(true);
        $process = Process::path(base_path())->timeout(600)->run([PHP_BINARY, 'artisan', 'system:deploy', '--verify-only', '--no-ansi']);
        $marker = Str::afterLast($process->output(), '@@RESULTS@@');
        $results = str_contains($process->output(), '@@RESULTS@@') ? json_decode(trim($marker), true) : null;

        if (! is_array($results) || $results === []) {
            $error = trim($process->errorOutput()) ?: trim($process->output()) ?: 'Doğrulama süreci sonuç vermedi';
            $ms = (int) ((hrtime(true) - $started) / 1_000_000);
            $this->record('Doğrulama süreci', self::FAIL, Str::limit(preg_replace('/\s+/', ' ', $error), 400), $ms);

            return false;
        }

        foreach ($results as $result) {
            $this->record($result['title'], $result['status'], $result['detail'], $result['ms']);

            if ($result['status'] === self::FAIL) {
                return false;
            }
        }

        return true;
    }

    // ── Phase 1 ─────────────────────────────────────────────────────────

    private function checkEnvironment(): string
    {
        if (blank(config('app.key'))) {
            throw new RuntimeException('APP_KEY boş. Çalıştırın: php artisan key:generate');
        }

        $url = (string) config('app.url');

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('APP_URL geçerli bir adres değil.');
        }

        if (app()->isProduction()) {
            if (! str_starts_with($url, 'https://')) {
                throw new RuntimeException('Canlıda APP_URL https ile başlamalı.');
            }

            if (config('app.debug')) {
                throw new RuntimeException('Canlıda APP_DEBUG=true: hata ayrıntıları kullanıcılara görünür.');
            }
        }

        // Test sites send mail and phone pushes only to a few people: shown
        // on every deploy so it is never carried to production unnoticed.
        $restricted = array_filter([
            filled(config('mail.always_to')) ? 'e-posta yalnızca '.config('mail.always_to') : null,
            filled(config('services.firebase.push_only_to')) ? 'telefon yalnızca '.config('services.firebase.push_only_to') : null,
        ]);

        return app()->environment().' · '.$url.($restricted !== [] ? ' · TEST KISITI: '.implode(', ', $restricted) : '');
    }

    private function checkPhp(): string
    {
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            throw new RuntimeException('PHP 8.4 gerekli, mevcut: '.PHP_VERSION);
        }

        $required = ['pdo_mysql', 'mbstring', 'openssl', 'curl', 'intl', 'zip', 'xml', 'fileinfo', 'gd', 'bcmath'];

        if (config('auth.ldap_login_enabled')) {
            $required[] = 'ldap';
        }

        $missing = array_values(array_filter($required, fn (string $extension): bool => ! extension_loaded($extension)));

        if ($missing !== []) {
            throw new RuntimeException('Eksik PHP eklentisi: '.implode(', ', $missing));
        }

        return 'PHP '.PHP_VERSION.' · '.count($required).' eklenti';
    }

    private function checkWritable(): string
    {
        $paths = [
            storage_path('framework/cache'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
            base_path('bootstrap/cache'),
        ];

        $locked = array_values(array_filter($paths, fn (string $path): bool => ! is_dir($path) || ! is_writable($path)));

        if ($locked !== []) {
            throw new RuntimeException('Yazılamıyor: '.implode(', ', array_map(fn (string $path): string => Str::after($path, base_path().'/'), $locked)));
        }

        return count($paths).' klasör yazılabilir';
    }

    private function checkDatabase(): string
    {
        $connection = DB::connection();
        $connection->getPdo();
        $driver = $connection->getDriverName();
        $version = $driver === 'sqlite' ? 'SQLite' : 'MySQL '.Str::before((string) $connection->selectOne('select version() as v')->v, '-');

        return $version.' · '.$connection->getDatabaseName();
    }

    private function checkInstallState(bool $fresh): string
    {
        $installed = Schema::hasTable('migrations');
        // Only the system administrator: an earlier --fresh stopped half way
        // and may be run again.
        $hasUsers = Schema::hasTable('users')
            && DB::table('users')->where('username', '!=', (string) config('app.admin.username'))->orWhereNull('username')->exists();

        if ($fresh && $hasUsers) {
            throw new RuntimeException('--fresh yalnızca boş veritabanında çalışır; bu veritabanında kullanıcılar var.');
        }

        if (! $fresh && ! $installed) {
            throw new RuntimeException('Veritabanı boş. İlk kurulum için: php artisan system:deploy --fresh');
        }

        // On an empty MySQL database Laravel first loads the squashed schema
        // (database/schema/mysql-schema.sql) with the mysql client.
        $dump = database_path('schema/'.DB::connection()->getDriverName().'-schema.sql');

        $neverMigrated = ! $installed || DB::table('migrations')->doesntExist();

        if ($neverMigrated && is_file($dump) && DB::connection()->getDriverName() === 'mysql'
            && (new ExecutableFinder)->find('mysql') === null) {
            throw new RuntimeException('Boş veritabanına kurulum için mysql istemcisi gerekiyor (database/schema/mysql-schema.sql yüklenir); imaj yeniden derlenmeli.');
        }

        $pending = $this->pendingMigrations();

        return ($fresh ? 'İlk kurulum' : 'Güncelleme').' · '.($pending === 0 ? 'şema güncel' : $pending.' bekleyen migration');
    }

    private function checkAdminCredentials(): string
    {
        $username = (string) config('app.admin.username');
        $password = (string) config('app.admin.password');

        if ($username === '') {
            throw new RuntimeException('APP_ADMIN_USERNAME boş.');
        }

        $weak = mb_strlen($password) < 12
            || in_array(Str::lower($password), self::WEAK_PASSWORDS, true)
            || Str::lower($password) === Str::lower($username)
            || ! preg_match('/[A-Za-z]/', $password)
            || ! preg_match('/\d/', $password);

        if ($weak) {
            throw new RuntimeException('APP_ADMIN_PASSWORD zayıf: en az 12 karakter, harf ve rakam içermeli.');
        }

        return 'Kullanıcı adı: '.$username;
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkFileStorage(): array|string
    {
        $disk = Storage::disk('s3');
        $path = 'health-checks/deploy-'.Str::uuid().'.txt';
        $content = 'deploy '.now()->toIso8601String();

        try {
            $disk->put($path, $content);

            if ($disk->get($path) !== $content) {
                throw new RuntimeException('Yazılan dosya geri okunamadı.');
            }

            // The same file without signing in: nobody may get it.
            $public = rescue(fn (): bool => Http::timeout(10)->get($disk->url($path))->body() === $content, false, false);
        } finally {
            rescue(fn () => $disk->delete($path), report: false);
        }

        $bucket = config('filesystems.disks.s3.bucket') ?: 's3';

        if ($public) {
            return [self::WARN, $bucket.' · DOSYALAR HERKESE AÇIK: adresi bilen giriş yapmadan açar. IT bucket\'ın anonim okuma iznini kaldırmalı'];
        }

        return 'Yazma, okuma ve silme çalışıyor, dışarıya kapalı · '.$bucket;
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkLdap(): array|string
    {
        if (! config('auth.ldap_login_enabled')) {
            return [self::SKIP, 'Kapalı (LDAP_LOGIN_ENABLED=false)'];
        }

        $hosts = array_filter((array) config('ldap.connections.'.config('ldap.default').'.hosts'));

        if ($hosts === []) {
            throw new RuntimeException('LDAP sunucusu tanımlı değil (LDAP_DEFAULT_HOSTS).');
        }

        Container::getDefaultConnection()->connect();

        return 'Bağlantı ve servis hesabı doğrulandı · '.implode(', ', $hosts);
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkKeycloak(): array|string
    {
        if (! config('services.keycloak.enabled')) {
            return [self::SKIP, 'Kapalı (KEYCLOAK_ENABLED=false)'];
        }

        $config = config('services.keycloak');
        $missing = array_keys(array_filter([
            'KEYCLOAK_BASE_URL' => $config['base_url'] ?? null,
            'KEYCLOAK_REALM' => $config['realms'] ?? null,
            'KEYCLOAK_CLIENT_ID' => $config['client_id'] ?? null,
            'KEYCLOAK_CLIENT_SECRET' => $config['client_secret'] ?? null,
            'KEYCLOAK_REDIRECT_URI' => $config['redirect'] ?? null,
        ], fn (mixed $value): bool => blank($value)));

        if ($missing !== []) {
            throw new RuntimeException('Eksik ayar: '.implode(', ', $missing));
        }

        $expectedRedirect = rtrim((string) config('app.url'), '/').'/auth/callback';

        if (rtrim((string) $config['redirect'], '/') !== $expectedRedirect) {
            throw new RuntimeException('KEYCLOAK_REDIRECT_URI, APP_URL ile uyuşmuyor; beklenen: '.$expectedRedirect);
        }

        $issuer = rtrim((string) $config['base_url'], '/').'/realms/'.$config['realms'];
        $discovery = Http::timeout(10)->acceptJson()->get($issuer.'/.well-known/openid-configuration');

        if (! $discovery->ok() || $discovery->json('issuer') !== $issuer) {
            throw new RuntimeException('Keycloak realm bulunamadı: '.$issuer.' (HTTP '.$discovery->status().')');
        }

        // The secret can only be wrong in one way: "invalid_client". Any
        // other answer (token, unauthorized_client) means it was accepted.
        $token = Http::timeout(10)->asForm()->acceptJson()->post((string) $discovery->json('token_endpoint'), [
            'grant_type' => 'client_credentials',
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
        ]);

        if ($token->json('error') === 'invalid_client') {
            throw new RuntimeException('Client ID veya secret hatalı (invalid_client).');
        }

        return 'Realm, client ve secret doğrulandı · '.$config['realms'].'/'.$config['client_id'];
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkMail(): array|string
    {
        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');

        if (app()->isProduction() && in_array($mailer, ['log', 'array'], true)) {
            return [self::WARN, "MAIL_MAILER={$mailer}: canlıda e-posta gönderilmez"];
        }

        if ($from === '') {
            return [self::WARN, 'MAIL_FROM_ADDRESS boş'];
        }

        return $mailer.' · '.$from;
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkHrSource(): array|string
    {
        if (config('hr.source') === 'kafka') {
            return $this->checkKafkaSource();
        }

        // A first install without personnel is not a working system.
        $problem = null;

        if (! config('database.connections.sqlsrv2')) {
            $problem = 'sqlsrv2 bağlantısı tanımlı değil';
        } else {
            try {
                DB::connection('sqlsrv2')->select('select 1 as ok');
            } catch (Throwable $exception) {
                $problem = 'Ulaşılamıyor ('.Str::limit($exception->getMessage(), 80).')';
            }
        }

        if ($problem === null) {
            return 'MSSQL bağlantısı çalışıyor';
        }

        if ($this->fresh) {
            throw new RuntimeException($problem.': ilk kurulumda personel listesi alınamaz.');
        }

        return [self::WARN, $problem.': personel senkronu çalışmaz'];
    }

    /**
     * Settings, broker, login (SASL) and topic of the GYS.HR personnel
     * feed. Unreachable: a first install stops, an update only warns.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkKafkaSource(): array|string
    {
        if (($missing = ConsumePersonnelCommand::missingSettings()) !== []) {
            throw new RuntimeException('Kafka ayarı eksik: '.implode(', ', $missing));
        }

        if (! extension_loaded('rdkafka')) {
            throw new RuntimeException('PHP rdkafka eklentisi yok (imaj yeniden derlenmeli).');
        }

        $kafka = config('hr.kafka');

        try {
            $partitions = $this->kafkaTopicPartitions($kafka);
        } catch (Throwable $exception) {
            $problem = KafkaCheckCommand::explain(Str::limit(HrKafka::reason($exception->getMessage()), 160));

            if ($this->fresh) {
                throw new RuntimeException($problem.': ilk kurulumda personel listesi alınamaz.');
            }

            return [self::WARN, $problem.': personel güncellenmez'];
        }

        return "Broker, giriş ve topic doğrulandı · {$kafka['topic']} · {$partitions} bölüm";
    }

    /**
     * @param  array<string, mixed>  $kafka
     */
    private function kafkaTopicPartitions(array $kafka): int
    {
        HrKafka::resetErrors();
        $conf = HrKafka::conf(['group.id' => (string) $kafka['group_id']]);

        $consumer = new KafkaConsumer($conf);

        try {
            $metadata = $consumer->getMetadata(false, $consumer->newTopic((string) $kafka['topic']), 10000);

            foreach ($metadata->getTopics() as $topic) {
                if ($topic->getErr() !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                    throw new RuntimeException('Topic okunamıyor: '.rd_kafka_err2str($topic->getErr()));
                }

                if (count($topic->getPartitions()) === 0) {
                    throw new RuntimeException('Topic bulunamadı: '.$kafka['topic']);
                }

                return count($topic->getPartitions());
            }
        } finally {
            $consumer->close();
        }

        throw new RuntimeException('Topic bulunamadı: '.$kafka['topic']);
    }

    // ── Phase 2 ─────────────────────────────────────────────────────────

    private function maintenance(bool $down): string
    {
        $mode = app()->maintenanceMode();

        if ($down) {
            if (! $mode->active()) {
                $this->callSilently('down', ['--retry' => 60, '--refresh' => 30]);
            }

            return 'Kullanıcılar bakım sayfası görüyor';
        }

        if ($mode->active()) {
            $this->callSilently('up');
        }

        return 'Sistem kullanıcılara açıldı';
    }

    private function migrate(): string
    {
        $pending = $this->pendingMigrations();

        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException(Str::limit(trim(Artisan::output()), 300));
        }

        if ($this->pendingMigrations() !== 0) {
            throw new RuntimeException('Migration sonrası hâlâ bekleyen adım var.');
        }

        return $pending === 0 ? 'Şema zaten güncel' : $pending.' migration uygulandı';
    }

    private function seedAccess(): string
    {
        $this->policiesBefore = array_map('basename', glob(app_path('Policies/*.php')) ?: []);

        if (Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]) !== 0) {
            throw new RuntimeException(Str::limit(trim(Artisan::output()), 300));
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->admin = User::withoutGlobalScopes()->where('username', config('app.admin.username'))->first();

        if (! $this->admin
            || ! $this->admin->status?->is(UserStatusEnum::ACTIVE)
            || ! $this->admin->hasRole('super_admin')
            || ! Hash::check((string) config('app.admin.password'), (string) $this->admin->password)) {
            throw new RuntimeException('SA hesabı hazırlanamadı (aktif, super_admin ve parolası doğru olmalı).');
        }

        $permissions = Permission::query()->count();

        if ($permissions < 20 || ! Permission::query()->where('name', 'view_any_team')->exists()) {
            throw new RuntimeException("Ekran yetkileri oluşmadı ({$permissions} yetki).");
        }

        $policies = glob(app_path('Policies/*.php')) ?: [];
        $unexpected = array_diff(array_map('basename', $policies), $this->policiesBefore);

        if ($unexpected !== []) {
            throw new RuntimeException('Kurulum beklenmeyen policy dosyası üretti: '.implode(', ', $unexpected));
        }

        return Role::query()->count().' rol · '.$permissions.' yetki · SA hazır';
    }

    /**
     * Daily encrypted backups; off only warns (a test site may skip them).
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkBackup(): array|string
    {
        if (! config('backup.enabled')) {
            return [self::WARN, 'Kapalı (BACKUP_ENABLED=false) · production için açılmalı'];
        }

        if (Str::length((string) config('backup.password')) < (int) config('backup.min_password_length')) {
            throw new RuntimeException('BACKUP_PASSWORD en az '.config('backup.min_password_length').' karakter olmalı.');
        }

        foreach (['mysqldump', 'gzip', 'openssl'] as $binary) {
            if (! Process::run(['sh', '-c', 'command -v '.$binary])->successful()) {
                throw new RuntimeException($binary.' bulunamadı (imajı yeniden oluşturun).');
            }
        }

        return 'Her gün '.config('backup.time').' · '.config('backup.keep_days').' gün saklanır · '.config('backup.disk').':'.config('backup.path');
    }

    /**
     * An update is backed up before the schema changes, so it can be rolled
     * back. A first install has nothing to keep.
     *
     * @return array{0: string, 1: string}|string
     */
    private function backupBeforeInstall(): array|string
    {
        if (! config('backup.enabled')) {
            return [self::SKIP, 'Yedekleme kapalı'];
        }

        if ($this->fresh) {
            return [self::SKIP, 'İlk kurulum; yedeklenecek veri yok'];
        }

        if (Artisan::call('db:backup', ['--label' => 'deploy']) !== 0) {
            throw new RuntimeException(Str::limit(trim(Artisan::output()), 300));
        }

        return Str::limit(trim(Artisan::output()), 150);
    }

    /**
     * Whatever stops working (SystemHealth) is told to the holders of the system
     * alerts permission; nobody, or nobody with an e-mail, only warns.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkAlertRecipients(): array|string
    {
        $recipients = SystemAlerts::recipients();
        $withMail = $recipients->filter(fn (User $user): bool => CompanyEmail::isCorporate($user->email))->count();
        $summary = $recipients->count().' kişi · '.$withMail.' kurumsal e-posta';

        if ($withMail === 0) {
            return [self::WARN, $summary.' · uyarılar e-postayla kimseye gitmez (Roller › Özel yetkiler › "'.RoleResource::permissionLabel(SystemAlerts::PERMISSION).'")'];
        }

        return $summary;
    }

    /**
     * No open account may belong to somebody who left; accounts HR does not
     * know at all are for an administrator to look at.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkLeaverAccess(): array|string
    {
        $closed = app(LeaverService::class)->handle()['accounts'];
        $access = app(AccountAccess::class);
        $open = User::query()->where('status', UserStatusEnum::ACTIVE)->get();

        if ($open->contains(fn (User $user): bool => $access->hasLeft($user))) {
            throw new RuntimeException('Ayrılmış personelin hesabı açık kaldı.');
        }

        $unknown = User::query()->where('status', UserStatusEnum::ACTIVE)->unknownToHr()->count();
        $summary = $open->count().' açık hesap · ayrılan yok'.($closed > 0 ? ' · şimdi kapatılan: '.$closed : '');

        return $unknown > 0
            ? [self::WARN, $summary.' · İK\'da kaydı bulunmayan '.$unknown.' hesap (Kullanıcılar › filtre: "'.__('ui.users_unknown_to_hr').'")']
            : $summary;
    }

    /**
     * A full disk stops MySQL and every site on the server: nearly full
     * stops the deploy before it writes a backup or anything else.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkDisk(): array|string
    {
        $usage = DiskSpace::usage();
        $summary = '%'.$usage['percent'].' dolu · '.$usage['free_gb'].' GB boş';

        if ($usage['percent'] >= DiskSpace::STOP_PERCENT) {
            throw new RuntimeException($summary.' · önce yer açın (ör. docker image prune -f, docker builder prune -f)');
        }

        if ($usage['percent'] >= DiskSpace::WARN_PERCENT) {
            return [self::WARN, $summary.' · yakında yer açılmalı'];
        }

        return $summary;
    }

    /**
     * Types that ask for manager approval need somebody of last resort for
     * people HR has no manager for; otherwise those requests fall to the
     * administrators.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkApprovers(): array|string
    {
        $types = TicketType::query()->where('is_active', true)->get()
            ->filter(fn (TicketType $type): bool => $type->approval_levels > 0
                || collect($type->form_fields ?? [])->contains(fn (array $field): bool => filled($field['approval_options_1'] ?? null) || filled($field['approval_options_2'] ?? null)))
            ->count();

        if ($types === 0) {
            return 'Onay isteyen talep tipi yok';
        }

        if (! app(ApprovalService::class)->hasFallbackApprovers()) {
            return [self::WARN, $types.' tipte onay var · yedek onaycı yok: İK\'da yöneticisi bulunamayanların talepleri sistem yöneticisine düşer (Roller › Özel yetkiler › "'.RoleResource::permissionLabel(ApprovalService::PERMISSION_FALLBACK).'")'];
        }

        return $types.' tipte onay · yedek onaycı tanımlı';
    }

    /**
     * Holidays are loaded by the seeder; SLA times skip them. The years of
     * the coming 30 and 90 days are checked (so the next year is due from
     * early October, and a finished year is no longer asked for). Warns when
     * such a year has no holiday, or misses official dates the seeder knows.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkHolidays(): array|string
    {
        $years = collect([now()->addDays(30)->year, now()->addDays(90)->year])->unique()->values();
        $problems = [];
        $summary = [];

        foreach ($years as $year) {
            $dates = Holiday::query()->whereYear('date', $year)->get()->map(fn (Holiday $holiday): string => $holiday->date->toDateString());
            $summary[] = "{$year}: {$dates->count()} gün";
            $missing = array_diff(array_keys(HolidaySeeder::HOLIDAYS[$year] ?? []), $dates->all());

            if ($dates->isEmpty()) {
                $problems[] = "{$year} tatilleri girilmemiş";
            } elseif ($missing !== []) {
                $problems[] = "{$year} resmi takviminden ".count($missing).' gün eksik';
            }
        }

        if ($problems !== []) {
            return [self::WARN, implode(' · ', $summary).' · '.implode(' · ', $problems).' (Talep Ayarları → Resmi Tatiller)'];
        }

        return implode(' · ', $summary);
    }

    /**
     * The personnel list is loaded during the install, so teams, pickers and
     * requests work the moment the system opens. A first install stops when
     * no active person arrives; an update only warns (the 5-minute sync
     * keeps trying).
     *
     * @return array{0: string, 1: string}|string
     */
    private function syncPersonnel(): array|string
    {
        if ($this->feedPaused()) {
            if ($this->fresh) {
                throw new RuntimeException('HR_KAFKA_PAUSED=true: ilk kurulumda personel listesi alınamaz.');
            }

            return [self::WARN, 'Personel yayını durdurulmuş (HR_KAFKA_PAUSED=true); mevcut liste kullanılıyor'];
        }

        try {
            $processed = config('hr.source') === 'kafka' ? $this->readKafkaBacklog() : app(EmployeeService::class)->getEmployees();
        } catch (Throwable $exception) {
            if ($this->fresh) {
                throw $exception;
            }

            return [self::WARN, 'Senkron başarısız; mevcut liste kullanılıyor ('.Str::limit($exception->getMessage(), 100).')'];
        }

        $active = Employee::query()->where('status', ActiveStatusEnum::ACTIVE)->count();

        if ($active === 0) {
            if ($this->fresh) {
                throw new RuntimeException('İK kaynağından hiç aktif personel gelmedi.');
            }

            return [self::WARN, 'Hiç aktif personel yok'];
        }

        $processedText = is_int($processed) ? number_format($processed, 0, ',', '.').' kayıt işlendi' : $processed;

        return $processedText.' · '.number_format($active, 0, ',', '.').' aktif personel';
    }

    /**
     * Phone pushes: the key file, and who they may reach on a test site.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkMobilePush(): array|string
    {
        $who = 'herkese gider';

        if (FcmService::isRestricted()) {
            $names = FcmService::onlyNames();
            $who = 'yalnızca '.implode(', ', $names);

            if (FcmService::onlyRecipients()->count() < count($names)) {
                return [self::WARN, 'PUSH_ONLY_TO: '.implode(', ', $names).' · bazıları tek bir aktif personel ve hesapla eşleşmedi; eşleşmeyene gitmez'];
            }
        }

        if (GysPushPublisher::enabled()) {
            // Phones go to the person's GYS registration: without a Keycloak id nobody is reached.
            if (GysPushPublisher::sendsPhonesByPerson() && FcmService::isRestricted()
                && ($missing = FcmService::onlyRecipients()->filter(fn (User $user): bool => FcmService::keycloakId($user) === null))->isNotEmpty()) {
                return [self::WARN, 'Keycloak kimliği olmadığı için telefona gitmez: '.$missing->map(fn (User $user): string => $user->employee?->name ?? $user->name)->implode(', ')];
            }

            return 'GYS Notification (Kafka) · telefon: '.(GysPushPublisher::sendsPhonesByPerson() ? 'kişi kimliğiyle (GYS uygulama kaydı)' : 'cihaz token\'ıyla').' · '.$who;
        }

        $file = FcmService::credentials(FcmToken::MOBILE);

        if ($file === null) {
            return [self::SKIP, "Firebase anahtarı yok (FIREBASE_MOBILE_CREDENTIALS); gönderilmez · gelince: {$who}"];
        }

        $project = json_decode((string) file_get_contents($file), true)['project_id'] ?? null;

        return blank($project) ? [self::WARN, 'Firebase anahtar dosyası okunamadı'] : "{$project} · {$who}";
    }

    /**
     * HR's work calendar (shifts, leave). Without it people's time follows
     * their team's calendar, so a problem only warns. The read is capped so
     * an unreachable feed cannot keep users on the maintenance page; the
     * scheduler reads the rest every five minutes.
     *
     * @return array{0: string, 1: string}|string
     */
    private function readWorkCalendar(): array|string
    {
        if (config('hr.source') !== 'kafka' || blank(config('hr.kafka.work_calendar_topic'))) {
            return [self::SKIP, 'HR_KAFKA_WORK_CALENDAR_TOPIC tanımlı değil; kişinin süresi ekip takvimiyle sayılır'];
        }

        if ($this->feedPaused()) {
            return [self::SKIP, 'HR_KAFKA_PAUSED=true; çalışma takvimi okunmuyor'];
        }

        try {
            $result = Process::path(base_path())->timeout(self::WORK_CALENDAR_SECONDS)->run([PHP_BINARY, 'artisan', 'hr:consume-work-calendar', '--no-ansi']);
        } catch (ProcessTimedOutException) {
            return [self::WARN, 'Çalışma takvimi '.self::WORK_CALENDAR_SECONDS.' sn içinde okunamadı (erişim izni ya da bağlantı); zamanlanmış görev 5 dakikada bir yeniden dener'];
        }

        $text = trim((string) preg_replace('/\s+/', ' ', $result->output()));
        $people = DB::table('work_calendar_states')->count();

        return $result->successful()
            ? Str::limit(trim(Str::after($text, 'Çalışma takvimi okundu ·')), 120).' · '.number_format($people, 0, ',', '.').' kişinin planı var'
            : [self::WARN, Str::limit($text ?: 'Çalışma takvimi okunamadı', 200)];
    }

    /**
     * A team without a calendar counts around the clock on every day HR sent
     * no plan for one of its people.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkFallbackCalendars(): array|string
    {
        $teams = Team::query()->where('is_active', true);
        $without = (clone $teams)->whereNull('work_calendar_id')->orderBy('name')->pluck('name');

        return match (true) {
            ! (clone $teams)->exists() => [self::SKIP, 'Henüz ekip yok'],
            $without->isNotEmpty() => [self::WARN, "{$without->count()} ekibin takvimi yok ({$without->take(3)->implode(', ')}".($without->count() > 3 ? '…' : '').'); İK planı olmayan kişi ve günlerde 7/24 sayılır (php artisan teams:fallback-calendar)'],
            default => $teams->count().' ekibin takvimi var',
        };
    }

    /**
     * HR's organization units. Teams work without them, so a problem only
     * warns.
     *
     * @return array{0: string, 1: string}|string
     */
    private function syncOrgUnits(): array|string
    {
        if (config('hr.source') !== 'kafka' || blank(config('hr.kafka.events_topic'))) {
            return [self::SKIP, 'HR_KAFKA_EVENTS_TOPIC tanımlı değil; ekip üyeleri elle girilir'];
        }

        $result = Process::path(base_path())->timeout(300)->run([PHP_BINARY, 'artisan', 'hr:sync-units', '--no-ansi']);
        $text = trim((string) preg_replace('/\s+/', ' ', $result->output()));

        return $result->successful()
            ? Str::limit(trim(Str::after($text, 'Organizasyon okundu ·')), 150)
            : [self::WARN, Str::limit($text ?: 'Organizasyon okunamadı', 200)];
    }

    private function feedPaused(): bool
    {
        return config('hr.source') === 'kafka' && (bool) config('hr.kafka.paused');
    }

    /**
     * Reads the personnel feed until every partition is drained, in its own
     * process like the Supervisor consumer.
     */
    private function readKafkaBacklog(): string
    {
        // The running consumer is in the same group: with a single partition
        // it could hold it and this read would wait for nothing. It is
        // stopped here and started again by the "new code" step.
        $conf = '/etc/supervisor/supervisord.conf';

        if (is_file($conf)) {
            Process::timeout(60)->run(['supervisorctl', '-c', $conf, 'stop', 'hr-consumer']);
        }

        $result = Process::path(base_path())->timeout(900)->run([
            PHP_BINARY, 'artisan', 'hr:consume-personnel', '--until-idle', '--no-ansi',
            // An empty database needs every message, also those this group read before.
            ...($this->fresh ? ['--from-start'] : []),
        ]);

        if ($result->failed()) {
            throw new RuntimeException('Kafka okunamadı: '.Str::limit(trim($result->errorOutput() ?: $result->output()), 300));
        }

        $summary = trim(Str::after(trim($result->output()), 'Personel yayını okundu'), " ·.\n");

        return $summary !== '' ? 'Kafka: '.$summary : 'Kafka okundu';
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkSettings(): array|string
    {
        $settings = app(GeneralSettings::class);
        $domains = $settings->mail_allowed_domains ?? [];

        if ($domains === []) {
            return [self::WARN, 'Kurumsal e-posta alan adları boş: panelden Genel Ayarlar\'da tanımlayın'];
        }

        return 'Yüklendi · '.count($domains).' kurumsal e-posta alan adı';
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function checkQueue(): array|string
    {
        $driver = (string) config('queue.default');

        if ($driver === 'database' && ! Schema::hasTable((string) config('queue.connections.database.table', 'jobs'))) {
            throw new RuntimeException('Kuyruk tablosu (jobs) yok.');
        }

        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        if ($driver === 'sync' && app()->isProduction()) {
            return [self::WARN, 'QUEUE_CONNECTION=sync: bildirimler isteği yavaşlatır, database önerilir'];
        }

        if ($failed > 0) {
            return [self::WARN, "{$driver} · {$failed} başarısız iş var (php artisan queue:failed)"];
        }

        return $driver;
    }

    /**
     * @return array{0: string, 1: string}|string
     */
    private function cache(): array|string
    {
        // Separate processes: config:cache boots a second application and
        // would leave this process pointing at it.
        $this->artisanProcess('optimize:clear');

        if (! app()->isProduction()) {
            return [self::SKIP, 'Temizlendi; '.app()->environment().' ortamında önbellek oluşturulmaz'];
        }

        foreach (['config:cache', 'route:cache', 'view:cache', 'event:cache', 'filament:optimize'] as $command) {
            $this->artisanProcess($command);
        }

        return 'Ayar, rota, görünüm, olay ve Filament önbellekleri hazır';
    }

    /**
     * Running queue workers keep the old code in memory; they finish their
     * current job and restart with the new one.
     *
     * @return array{0: string, 1: string}|string
     */
    private function restartWorkers(): array|string
    {
        $done = [];

        if (config('queue.default') !== 'sync') {
            $this->artisanProcess('queue:restart');
            $done[] = 'kuyruk işleyicileri mevcut işi bitirip yeni kodla başlayacak';
        }

        $conf = '/etc/supervisor/supervisord.conf';

        // On a new server the programs first started without vendor/ or a
        // database and Supervisor gave up on them: bring those back.
        if (is_file($conf)) {
            Process::timeout(60)->run(['supervisorctl', '-c', $conf, 'start', 'all']);
        }

        if (is_file($conf) && str_contains((string) @file_get_contents($conf), '[program:hr-consumer]')) {
            $restart = Process::timeout(60)->run(['supervisorctl', '-c', $conf, 'restart', 'hr-consumer']);

            if (config('hr.source') === 'kafka' && ! $this->feedPaused() && $restart->failed()) {
                throw new RuntimeException('Personel tüketicisi yeniden başlatılamadı: '.Str::limit(trim($restart->output().$restart->errorOutput()), 200));
            }

            $done[] = 'personel tüketicisi yeniden başlatıldı';
        }

        if ($done === []) {
            return [self::SKIP, 'Yeniden başlatılacak işleyici yok'];
        }

        return Str::ucfirst(implode(', ', $done));
    }

    // ── Phase 3 ─────────────────────────────────────────────────────────

    private function smokeHealth(HttpKernel $kernel): string
    {
        $status = $this->visit($kernel, '/up')['status'];

        if ($status !== 200) {
            throw new RuntimeException("HTTP {$status}");
        }

        return 'HTTP 200';
    }

    private function smokeLogin(HttpKernel $kernel): string
    {
        $page = $this->visit($kernel, '/auth');

        if ($page['status'] !== 200 || ! str_contains($page['body'], 'name="username"')) {
            throw new RuntimeException("HTTP {$page['status']}".($page['error'] ? ' · '.$page['error'] : ''));
        }

        return 'Açılıyor'.(config('services.keycloak.enabled') ? ' · kurumsal giriş butonu var' : '');
    }

    private function smokePanel(HttpKernel $kernel): string
    {
        $admin = $this->admin ?? User::withoutGlobalScopes()->where('username', config('app.admin.username'))->firstOrFail();
        $panel = Filament::getPanel('dashboard');
        Filament::setCurrentPanel($panel);

        $screens = ['Ana sayfa' => $panel->getUrl()];

        foreach ($panel->getResources() as $resource) {
            if ($resource::hasPage('index')) {
                $screens[$resource::getNavigationLabel()] = $resource::getUrl('index');
            }
        }

        foreach ($panel->getPages() as $page) {
            if ($page !== Dashboard::class) {
                $screens[$page::getNavigationLabel()] = $page::getUrl();
            }
        }

        $broken = [];

        foreach ($screens as $label => $url) {
            $page = $this->visit($kernel, $url, $admin);

            if ($page['status'] !== 200) {
                $broken[] = "{$label} (HTTP {$page['status']}".($page['error'] ? ': '.Str::limit($page['error'], 120) : '').')';
            }
        }

        if ($broken !== []) {
            throw new RuntimeException(count($broken).'/'.count($screens).' ekran açılmadı: '.implode('; ', $broken));
        }

        return count($screens).' ekranın hepsi açıldı';
    }

    private function checkSchedule(): string
    {
        Artisan::call('schedule:list');
        $list = Artisan::output();
        $personnelJob = config('hr.source') === 'kafka' ? 'hr:maintain-personnel' : 'employee:sync';
        $readsCalendar = config('hr.source') === 'kafka' && filled(config('hr.kafka.work_calendar_topic')) && ! $this->feedPaused();
        $jobs = [$personnelJob, 'process-team-ticket-sla', 'system:check', ...($readsCalendar ? ['hr:consume-work-calendar'] : [])];
        $missing = array_values(array_filter($jobs, fn (string $job): bool => ! str_contains($list, $job)));

        if ($missing !== []) {
            throw new RuntimeException('Tanımlı değil: '.implode(', ', $missing));
        }

        return (config('hr.source') === 'kafka' ? 'Personel bakımı' : 'Personel senkronu')
            .($readsCalendar ? ', çalışma takvimi' : '').' ve SLA takibi 5 dakikada bir';
    }

    /**
     * The scheduler (personnel sync, SLA), the queue workers (unless the
     * queue is sync) and, with HR_SOURCE=kafka, the personnel consumer must
     * be running under Supervisor.
     *
     * @return array{0: string, 1: string}|string
     */
    private function checkWorkers(): array|string
    {
        $needQueue = config('queue.default') !== 'sync';
        $needConsumer = config('hr.source') === 'kafka' && ! $this->feedPaused();

        // Workers were just told to restart with the new code: give them a
        // little time to come back before calling one of them down.
        $deadline = microtime(true) + 30;

        do {
            $lines = $this->supervisorStatus();

            if ($lines->isEmpty()) {
                return [self::WARN, 'Supervisor\'a ulaşılamadı; zamanlayıcı ve işleyiciler doğrulanamadı'];
            }

            $scheduler = $lines->filter(fn (string $line): bool => str_contains($line, 'scheduler'));
            $workers = $lines->filter(fn (string $line): bool => Str::contains($line, ['worker', 'queue']));
            $consumer = $lines->filter(fn (string $line): bool => str_starts_with($line, 'hr-consumer'));
            $down = $scheduler->merge($needQueue ? $workers : [])->merge($needConsumer ? $consumer : [])->reject(fn (string $line): bool => str_contains($line, 'RUNNING'));
            $settled = $down->isEmpty() || $down->contains(fn (string $line): bool => str_contains($line, 'FATAL'));

            if (! $settled) {
                usleep(2_000_000);
            }
        } while (! $settled && microtime(true) < $deadline);

        if ($needConsumer && $consumer->isEmpty()) {
            throw new RuntimeException('Personel tüketicisi (hr-consumer) Supervisor\'da tanımlı değil.');
        }

        if ($scheduler->isEmpty()) {
            throw new RuntimeException('Zamanlayıcı (laravel-scheduler) tanımlı değil: personel senkronu ve SLA takibi çalışmaz.');
        }

        if ($needQueue && $workers->isEmpty()) {
            throw new RuntimeException('Kuyruk işleyicisi (laravel-worker) tanımlı değil: bildirimler gönderilmez.');
        }

        if ($down->isNotEmpty()) {
            throw new RuntimeException('Çalışmıyor: '.$down->map(fn (string $line): string => trim(preg_replace('/\s+/', ' ', Str::before($line, ' pid')) ?? $line))->implode(', '));
        }

        return 'Zamanlayıcı'.($needQueue ? ', '.$workers->count().' kuyruk işleyicisi' : '').($needConsumer ? ', personel tüketicisi' : '').' çalışıyor';
    }

    /**
     * Program lines of "supervisorctl status", empty when Supervisor is not
     * reachable.
     *
     * @return Collection<int, string>
     */
    private function supervisorStatus(): Collection
    {
        $conf = '/etc/supervisor/supervisord.conf';
        $result = is_file($conf) ? Process::timeout(10)->run(['supervisorctl', '-c', $conf, 'status']) : null;

        return collect(explode("\n", trim((string) $result?->output())))
            ->filter(fn (string $line): bool => preg_match('/\b(RUNNING|STOPPED|STARTING|BACKOFF|EXITED|FATAL)\b/', $line) === 1)
            ->values();
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * An in-process request through the full HTTP stack (middleware,
     * Filament, Livewire), optionally as the given user.
     *
     * @return array{status: int, body: string, error: ?string}
     */
    private function visit(HttpKernel $kernel, string $url, ?User $as = null): array
    {
        $request = Request::create($url, 'GET');

        if ($as) {
            Auth::guard('web')->setUser($as);
        }

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        Auth::guard('web')->forgetUser();

        return [
            'status' => $response->getStatusCode(),
            'body' => (string) $response->getContent(),
            'error' => isset($response->exception) && $response->exception ? $response->exception->getMessage() : null,
        ];
    }

    private function artisanProcess(string $command): void
    {
        $result = Process::path(base_path())->timeout(300)->run([PHP_BINARY, 'artisan', $command, '--no-ansi']);

        if ($result->failed()) {
            throw new RuntimeException("{$command} başarısız: ".Str::limit(trim($result->errorOutput() ?: $result->output()), 300));
        }
    }

    private function pendingMigrations(): int
    {
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return count($migrator->getMigrationFiles([database_path('migrations')]));
        }

        $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));

        return count(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
    }

    /**
     * @param  array<string, Closure>  $steps
     */
    private function runSteps(array $steps): bool
    {
        foreach ($steps as $title => $step) {
            $decorated = $this->output->isDecorated();

            if ($decorated) {
                $this->output->write('  <fg=gray>◌</> '.$title.' <fg=gray>…</>');
            }

            $result = $this->runStep($title, $step);

            if ($decorated) {
                $this->output->write("\r\033[2K");
            }

            $this->record($title, $result['status'], $result['detail'], $result['ms']);

            if ($result['status'] === self::FAIL) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{title: string, status: string, detail: string, ms: int}
     */
    private function runStep(string $title, Closure $step): array
    {
        $started = hrtime(true);

        try {
            $outcome = $step();
            [$status, $detail] = is_array($outcome) ? $outcome : [self::OK, (string) $outcome];
        } catch (Throwable $exception) {
            [$status, $detail] = [self::FAIL, $this->describe($exception)];
            Log::error('system:deploy adımı başarısız: '.$title, ['error' => $exception->getMessage()]);
        }

        return ['title' => $title, 'status' => $status, 'detail' => $detail, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)];
    }

    private function record(string $title, string $status, string $detail, int $ms): void
    {
        $this->results[] = ['phase' => $this->phase, 'title' => $title, 'status' => $status, 'detail' => $detail, 'ms' => $ms];
        $this->line($this->stepLine($title, $status, $detail, $ms));
    }

    private function describe(Throwable $exception): string
    {
        $message = trim($exception->getMessage()) ?: $exception::class;

        return Str::limit(preg_replace('/\s+/', ' ', $message), 400);
    }

    private function stepLine(string $title, string $status, string $detail, int $ms): string
    {
        [$icon, $color] = match ($status) {
            self::OK => ['✔', 'green'],
            self::WARN => ['!', 'yellow'],
            self::SKIP => ['–', 'gray'],
            default => ['✖', 'red'],
        };

        $time = $ms >= 1000 ? number_format($ms / 1000, 1, ',', '').' sn' : $ms.' ms';
        $dots = str_repeat('·', max(2, 30 - mb_strlen($title)));
        $detail = OutputFormatter::escape($detail);

        $line = "  <fg={$color};options=bold>{$icon}</> {$title} <fg=gray>{$dots}</> ";
        $line .= $status === self::FAIL ? "<fg=red>{$detail}</>" : ($status === self::WARN ? "<fg=yellow>{$detail}</>" : $detail);

        return $line." <fg=gray>{$time}</>";
    }

    private function banner(bool $fresh): void
    {
        $version = $this->version();
        $name = $this->turkishUpper((string) config('app.name'));

        $this->newLine();
        $this->line('  <fg=blue>╭'.str_repeat('─', self::WIDTH).'╮</>');
        $this->boxLine('<fg=blue;options=bold>▲</>  <options=bold>'.OutputFormatter::escape($name).'</>', 3 + mb_strlen($name));
        $subtitle = $fresh ? 'İlk kurulum ve doğrulama' : 'Güncelleme ve doğrulama';
        $this->boxLine('   <fg=gray>'.$subtitle.'</>', 3 + mb_strlen($subtitle));
        $meta = 'Ortam: '.app()->environment().'   Sürüm: '.$version.'   '.now()->format('d.m.Y H:i');
        $this->boxLine('   <fg=gray>'.$meta.'</>', 3 + mb_strlen($meta));
        $this->line('  <fg=blue>╰'.str_repeat('─', self::WIDTH).'╯</>');
    }

    private function turkishUpper(string $text): string
    {
        return mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], $text));
    }

    /**
     * Short commit of the deployed code, read from .git (the container may
     * have no git binary).
     */
    private function version(): string
    {
        $head = @file_get_contents(base_path('.git/HEAD'));

        if ($head === false) {
            return '—';
        }

        $head = trim($head);

        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $hash = @file_get_contents(base_path('.git/'.$ref));

            if ($hash === false) {
                $packed = (string) @file_get_contents(base_path('.git/packed-refs'));
                $hash = preg_match('/^([0-9a-f]{40}) '.preg_quote($ref, '/').'$/m', $packed, $match) ? $match[1] : '';
            }

            $head = trim((string) $hash);
        }

        return $head !== '' ? substr($head, 0, 7) : '—';
    }

    private function boxLine(string $content, int $visibleLength): void
    {
        $this->line('  <fg=blue>│</> '.$content.str_repeat(' ', max(0, self::WIDTH - 1 - $visibleLength)).'<fg=blue>│</>');
    }

    private function phase(int $number, string $title, string $hint): void
    {
        $this->phase = $title;
        $label = " {$number}/3  {$title} ";
        $this->newLine();
        $this->line('  <fg=blue;options=bold>━━'.$label.'</><fg=blue>'.str_repeat('━', max(4, self::WIDTH - 2 - mb_strlen($label))).'</>');
        $this->line('  <fg=gray>'.$hint.'</>');
        $this->newLine();
    }

    private function finish(bool $success, ?string $reason = null): int
    {
        $counts = collect($this->results)->countBy('status');
        $total = collect($this->results)->sum('ms');

        $this->newLine();
        $this->table(
            ['Aşama', 'Adım', 'Durum', 'Süre'],
            collect($this->results)->map(fn (array $row): array => [
                $row['phase'],
                $row['title'],
                match ($row['status']) {
                    self::OK => '<fg=green>✔ Tamam</>',
                    self::WARN => '<fg=yellow>! Uyarı</>',
                    self::SKIP => '<fg=gray>– Atlandı</>',
                    default => '<fg=red>✖ Hata</>',
                },
                $row['ms'] >= 1000 ? number_format($row['ms'] / 1000, 1, ',', '').' sn' : $row['ms'].' ms',
            ])->all(),
            'box',
        );

        $summary = sprintf('%d tamam · %d uyarı · %d atlandı · %s sn',
            $counts[self::OK] ?? 0, $counts[self::WARN] ?? 0, $counts[self::SKIP] ?? 0, number_format($total / 1000, 1, ',', ''));

        $this->newLine();

        if ($success) {
            $this->resultBox('green', '✔  SİSTEM HAZIR', [
                'Adres: '.config('app.url'),
                'Yönetici: '.config('app.admin.username'),
                $summary,
            ]);

            if (($counts[self::WARN] ?? 0) > 0) {
                $this->line('  <fg=yellow>Uyarılar sistemi durdurmaz ama gözden geçirilmeli (yukarıda sarı satırlar).</>');
                $this->newLine();
            }

            Log::info('system:deploy tamamlandı.', ['summary' => $summary]);

            return self::SUCCESS;
        }

        $failed = collect($this->results)->firstWhere('status', self::FAIL);

        $this->resultBox('red', '✖  KURULUM DURDURULDU', [
            (string) $reason,
            'Hatalı adım: '.($failed['title'] ?? '—'),
            'Sorunu giderip komutu yeniden çalıştırın; tamamlanan adımlar güvenle tekrarlanır.',
        ]);

        Log::error('system:deploy durduruldu.', ['reason' => $reason, 'step' => $failed['title'] ?? null, 'error' => $failed['detail'] ?? null]);

        return self::FAILURE;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function resultBox(string $color, string $title, array $lines): void
    {
        $this->line("  <fg={$color}>╭".str_repeat('─', self::WIDTH).'╮</>');
        $this->line("  <fg={$color}>│</> <fg={$color};options=bold>{$title}</>".str_repeat(' ', max(0, self::WIDTH - 1 - mb_strlen($title)))."<fg={$color}>│</>");

        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, self::WIDTH - 4, "\n")) as $part) {
                $this->line("  <fg={$color}>│</>   ".OutputFormatter::escape($part).str_repeat(' ', max(0, self::WIDTH - 3 - mb_strlen($part)))."<fg={$color}>│</>");
            }
        }

        $this->line("  <fg={$color}>╰".str_repeat('─', self::WIDTH).'╯</>');
        $this->newLine();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\SystemCheckEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Pages\SystemStatus as SystemStatusPage;
use App\Filament\Widgets\SystemStatus;
use App\Models\Employee;
use App\Models\User;
use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * "Sistem durumu": what stopped is told once, by bell and mail, to the
 * holders of the system alerts right and to nobody else; they alone see the
 * page and its line on the dashboard.
 */
class SystemHealthTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        // Only the always-watched checks, whatever .env says.
        config([
            'hr.source' => 'mssql', 'backup.enabled' => false, 'mail.default' => 'array',
            'filesystems.disks.s3.bucket' => null, 'queue.default' => 'sync', 'services.keycloak.enabled' => false,
        ]);
        $this->admin = User::factory()->create(['status' => UserStatusEnum::ACTIVE, 'email' => 'sistem@gursoygrup.com.tr']);
        $this->admin->givePermissionTo(SystemAlerts::PERMISSION);
        $this->allWell();
    }

    private function allWell(): void
    {
        foreach (SystemCheckEnum::cases() as $check) {
            SystemHealth::succeeded($check);
        }
    }

    /**
     * @return Collection<int, string>
     */
    private function mails(): Collection
    {
        return Mail::getSymfonyTransport()->messages()->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getSubject());
    }

    /**
     * @return array<string, mixed>
     */
    private function statusOf(SystemCheckEnum $check): array
    {
        return SystemHealth::statuses()->firstWhere('check', $check);
    }

    public function test_one_failed_run_alarms_nobody_a_stopped_job_is_told_once(): void
    {
        SystemHealth::failed(SystemCheckEnum::Sla, 'Kısa kesinti');
        SystemHealth::run();
        $this->assertCount(0, $this->mails());

        $this->travel(21)->minutes();
        SystemHealth::succeeded(SystemCheckEnum::Approvals);
        SystemHealth::run();
        SystemHealth::run();

        $this->assertCount(1, $this->mails());
        $this->assertStringContainsString('Sistem uyarısı: SLA takibi çalışmıyor', $this->mails()->first());
        $this->assertSame(1, $this->admin->notifications()->count());

        $html = Mail::getSymfonyTransport()->messages()->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Süre uyarıları gitmez', $html);
        $this->assertStringContainsString('laravel-scheduler', $html);
    }

    public function test_it_reminds_after_a_day_and_tells_the_recovery_once(): void
    {
        $this->travel(21)->minutes();
        SystemHealth::succeeded(SystemCheckEnum::Approvals);
        SystemHealth::run();

        $this->travel(25)->hours();
        SystemHealth::succeeded(SystemCheckEnum::Approvals);
        SystemHealth::succeeded(SystemCheckEnum::Cleanup);
        SystemHealth::run();
        $this->assertStringContainsString('(sürüyor)', $this->mails()->last());

        SystemHealth::succeeded(SystemCheckEnum::Sla);
        SystemHealth::run();
        SystemHealth::run();

        $this->assertCount(3, $this->mails());
        $this->assertStringContainsString('Düzeldi: SLA takibi', $this->mails()->last());
        $this->assertSame(3, $this->admin->notifications()->count());
    }

    public function test_what_stops_together_comes_in_one_mail(): void
    {
        $this->travel(50)->minutes();
        SystemHealth::run();

        $this->assertCount(1, $this->mails());
        $this->assertStringContainsString('2 konu (SLA takibi, Onay kontrolü)', $this->mails()->first());
    }

    public function test_a_failed_backup_is_told_at_once_with_its_reason(): void
    {
        config(['backup.enabled' => true, 'backup.password' => 'kisa']);

        $this->artisan('db:backup')->assertExitCode(1);
        SystemHealth::run();

        $this->assertStringContainsString('Veritabanı yedeği alınamadı', $this->mails()->first());
        $this->assertStringContainsString('BACKUP_PASSWORD', $this->statusOf(SystemCheckEnum::Backup)['reason']);
    }

    public function test_only_active_holders_of_the_right_hear(): void
    {
        User::factory()->create(['status' => UserStatusEnum::ACTIVE])->assignRole('manager');
        $closed = User::factory()->create(['status' => UserStatusEnum::INACTIVE]);
        $closed->givePermissionTo(SystemAlerts::PERMISSION);
        // Left today; the account has not been closed yet.
        $left = Employee::factory()->create(['email' => 'giden@gursoygrup.com.tr', 'status' => 0]);
        $leaver = User::factory()->create(['status' => UserStatusEnum::ACTIVE, 'email' => $left->email]);
        $leaver->givePermissionTo(SystemAlerts::PERMISSION);

        $this->assertSame([$this->admin->id], SystemAlerts::recipients()->pluck('id')->all());
    }

    public function test_a_broken_mail_server_rings_the_bell_and_the_mails_follow_when_it_is_back(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->travel(21)->minutes();
        SystemHealth::succeeded(SystemCheckEnum::Approvals);
        SystemHealth::probe();
        SystemHealth::run();
        SystemHealth::run();

        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertSame('E-posta sunucusu yanıt vermiyor.', $this->statusOf(SystemCheckEnum::Mail)['reason']);
        $this->assertNull(DB::table('system_checks')->where('name', 'sla')->value('mailed_at'));

        SystemHealth::succeeded(SystemCheckEnum::Mail);
        config(['mail.mailers.smtp' => ['transport' => 'array']]);
        Mail::purge('smtp');
        SystemHealth::run();

        $subjects = $this->mails()->implode(' | ');
        $this->assertStringContainsString('Düzeldi: E-posta sunucusu', $subjects);
        $this->assertStringContainsString('SLA takibi çalışmıyor', $subjects);
    }

    public function test_waiting_and_given_up_notices_are_a_problem(): void
    {
        config(['queue.default' => 'database']);
        $job = fn (int $minutesAgo, ?int $reserved = null): array => [
            'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'created_at' => now()->getTimestamp(),
            'available_at' => now()->subMinutes($minutesAgo)->getTimestamp(),
            'reserved_at' => $reserved === null ? null : now()->subMinutes($reserved)->getTimestamp(),
        ];
        $this->assertSame('Bekleyen yok', $this->statusOf(SystemCheckEnum::Queue)['state']);

        DB::table('jobs')->insert([$job(2), $job(-5), $job(30, 1)]);
        $this->assertFalse($this->statusOf(SystemCheckEnum::Queue)['broken'], 'fresh, delayed and running jobs are normal');

        DB::table('jobs')->insert($job(15));
        $this->assertTrue($this->statusOf(SystemCheckEnum::Queue)['broken']);
        $this->assertStringContainsString('15 dakikadır', $this->statusOf(SystemCheckEnum::Queue)['reason']);

        DB::table('jobs')->delete();
        for ($i = 0; $i < SystemHealth::FAILED_JOBS_LIMIT; $i++) {
            DB::table('failed_jobs')->insert(['uuid' => "u{$i}", 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        }
        $this->assertStringContainsString('5 bildirim gönderilemedi', $this->statusOf(SystemCheckEnum::Queue)['reason']);
        $this->travel(61)->minutes();
        $this->assertFalse($this->statusOf(SystemCheckEnum::Queue)['broken']);
    }

    public function test_file_storage_is_tried_for_real(): void
    {
        $root = storage_path('framework/testing/health');
        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => $root, 'bucket' => 'x']]);
        DB::table('system_checks')->where('name', 'files')->delete();

        SystemHealth::probe();
        $this->assertNotNull($this->statusOf(SystemCheckEnum::Files)['last_success_at']);

        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => '/proc/yok', 'bucket' => 'x']]);
        $this->travel(21)->minutes();
        SystemHealth::probe();
        $this->assertSame('Deneme dosyası yazılamadı ya da geri okunamadı.', $this->statusOf(SystemCheckEnum::Files)['reason']);
        File::deleteDirectory($root);
    }

    public function test_the_corporate_sign_in_is_tried(): void
    {
        config(['services.keycloak' => ['enabled' => true, 'base_url' => 'https://giris.test', 'realms' => 'gursoy']]);
        $answers = ['issuer' => 'https://giris.test/realms/gursoy'];
        Http::fake(function () use (&$answers) {
            return Http::response($answers ?? 'bakımda', $answers ? 200 : 503);
        });

        $this->travel(21)->minutes();
        SystemHealth::probe();
        $this->assertFalse($this->statusOf(SystemCheckEnum::Login)['broken']);

        $answers = null;
        $this->travel(21)->minutes();
        SystemHealth::probe();
        $this->assertStringContainsString('yanıt vermiyor', $this->statusOf(SystemCheckEnum::Login)['reason']);
    }

    public function test_an_open_screen_closes_when_the_right_is_taken_away(): void
    {
        $line = Livewire::actingAs($this->admin)->test(SystemStatus::class)->assertSee('Sistem sorunsuz');
        $page = Livewire::test(SystemStatusPage::class)->assertSee('SLA takibi');

        $this->admin->revokePermissionTo(SystemAlerts::PERMISSION);
        auth()->user()->refresh();

        // The dashboard line empties itself without a window over the page.
        $line->call('$refresh')->assertOk()->assertDontSee('Sistem sorunsuz')->assertDontSeeHtml('wire:poll');
        $page->call('$refresh')->assertRedirect();
    }

    public function test_a_check_that_never_ran_or_just_failed_is_not_shown_as_well(): void
    {
        DB::table('system_checks')->where('name', 'sla')->delete();
        $this->assertSame(SystemHealth::LEVEL_WAITING, $this->statusOf(SystemCheckEnum::Sla)['level']);
        $this->assertStringContainsString('1 kontrol ilk çalışmasını', SystemHealth::summary(SystemHealth::statuses())['title']);

        SystemHealth::failed(SystemCheckEnum::Sla, 'Ulaşılamadı');
        $this->assertSame(SystemHealth::LEVEL_RETRY, $this->statusOf(SystemCheckEnum::Sla)['level']);
        $this->assertFalse($this->statusOf(SystemCheckEnum::Sla)['broken'], 'nobody is alarmed yet');
        Livewire::actingAs($this->admin)->test(SystemStatusPage::class)->assertSee('Ulaşılamadı')->assertSee('yeniden denenecek');
    }

    public function test_a_silent_personnel_consumer_is_noticed(): void
    {
        config(['hr.source' => 'kafka', 'hr.kafka.paused' => false]);
        $this->travel(21)->minutes();
        SystemHealth::probe();

        $this->assertStringContainsString('hr-consumer', $this->statusOf(SystemCheckEnum::PersonnelFeed)['reason']);
    }

    public function test_only_what_the_site_uses_is_watched(): void
    {
        $this->assertSame(['sla', 'approvals', 'cleanup', 'disk'], SystemHealth::statuses()->map(fn (array $status): string => $status['check']->value)->all());

        config(['hr.source' => 'kafka', 'hr.kafka.paused' => false, 'hr.kafka.work_calendar_topic' => 'a', 'hr.kafka.events_topic' => 'b',
            'queue.default' => 'database', 'mail.default' => 'smtp', 'filesystems.disks.s3.bucket' => 'x', 'backup.enabled' => true, 'services.keycloak.enabled' => true]);
        $this->assertCount(count(SystemCheckEnum::cases()), SystemHealth::statuses());
    }

    public function test_jobs_report_their_result_and_errors_still_surface(): void
    {
        DB::table('system_checks')->delete();
        config(['hr.source' => 'kafka']);
        $this->artisan('hr:maintain-personnel')->assertExitCode(0);
        $this->artisan('system:prune')->assertExitCode(0);
        $this->assertNotNull(DB::table('system_checks')->where('name', 'personnel_upkeep')->value('last_success_at'));
        $this->assertNotNull(DB::table('system_checks')->where('name', 'cleanup')->value('last_success_at'));

        $this->expectException(RuntimeException::class);
        SystemHealth::watch(SystemCheckEnum::Sla, fn () => throw new RuntimeException('Bozuldu'));
    }

    public function test_a_database_error_leaks_no_values(): void
    {
        SystemHealth::failed(SystemCheckEnum::Sla, new QueryException('mysql', 'select 12345678901', [], new PDOException('12345678901')));

        $this->assertStringNotContainsString('12345678901', (string) DB::table('system_checks')->where('name', 'sla')->value('last_error'));
    }

    public function test_a_visit_checks_when_the_scheduler_has_stopped(): void
    {
        $this->travel(50)->minutes();
        Cache::flush();
        $this->actingAs(User::factory()->create(['status' => UserStatusEnum::ACTIVE]))->get('/')->assertOk();
        $this->app->terminate();

        $this->assertCount(1, $this->mails());
    }

    public function test_the_screens_are_only_for_those_who_get_the_alerts(): void
    {
        $url = SystemStatusPage::getUrl();
        $other = User::factory()->create(['status' => UserStatusEnum::ACTIVE]);
        $other->assignRole('manager');
        $this->actingAs($other)->get('/')->assertOk()->assertDontSeeLivewire(SystemStatus::class)->assertDontSee($url);
        $this->get($url)->assertForbidden();

        $this->actingAs($this->admin)->get('/')->assertOk()->assertSeeLivewire(SystemStatus::class)->assertSee($url);
        $this->get($url)->assertOk()->assertSee('SLA takibi')->assertSee($this->admin->name)->assertDontSee('ui.system');
        $this->assertNull(SystemStatusPage::getNavigationBadge());

        $this->travel(21)->minutes();
        SystemHealth::succeeded(SystemCheckEnum::Approvals);
        Livewire::test(SystemStatus::class)->assertSee('1 sorun var')->assertSee('SLA takibi çalışmıyor')->assertDontSee('ui.system');
        Livewire::test(SystemStatusPage::class)->assertSee('Süre uyarıları gitmez')->assertSee('laravel-scheduler')->assertDontSee('ui.system');
        $this->assertSame('1', SystemStatusPage::getNavigationBadge());
    }

    public function test_every_check_has_all_its_texts(): void
    {
        foreach (SystemCheckEnum::cases() as $check) {
            foreach (['', '_problem', '_impact', '_schedule', '_advice'] as $part) {
                $this->assertTrue(trans()->has("ui.system_check_{$check->value}{$part}"), $check->value.$part);
            }
            $this->assertTrue(trans()->has('ui.system_group_'.$check->group()));
        }
    }

    public function test_the_check_is_scheduled(): void
    {
        $this->app->make(Kernel::class)->call('schedule:list');
        $this->assertStringContainsString('system:check', $this->app->make(Kernel::class)->output());
    }
}

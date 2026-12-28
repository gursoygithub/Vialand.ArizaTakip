<?php

namespace App\Console\Commands;

use App\Enums\SystemCheckEnum;
use App\Services\SystemHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Nightly clean-up of what only grows and is not needed after a while, so
 * the database stays quick. Requests, their history, SLA cycles,
 * exemptions and delegations are never touched: reports and audits rest on
 * them.
 */
class PruneOldDataCommand extends Command
{
    /**
     * Table => days kept.
     */
    public const KEEP_DAYS = [
        'activity_log' => 180,
        'notifications_read' => 90,
        'notifications' => 180,
        'failed_jobs' => 30,
        'work_calendar' => 180,
        'hr_failed_messages' => 90,
        'ticket_views' => 90,
    ];

    protected $signature = 'system:prune';

    protected $description = 'Eski işlem kayıtlarını, okunmuş bildirimleri ve eski takvim günlerini temizler';

    public function handle(): int
    {
        return SystemHealth::watch(SystemCheckEnum::Cleanup, fn (): int => $this->prune());
    }

    private function prune(): int
    {
        $days = self::KEEP_DAYS;
        $date = fn (string $key) => now()->subDays($days[$key]);

        $removed = [
            'işlem geçmişi' => DB::table('activity_log')->where('created_at', '<', $date('activity_log'))->delete(),
            'bildirim' => DB::table('notifications')
                ->where(fn ($q) => $q->where(fn ($r) => $r->whereNotNull('read_at')->where('read_at', '<', $date('notifications_read')))
                    ->orWhere('created_at', '<', $date('notifications')))
                ->delete(),
            'başarısız iş' => DB::table('failed_jobs')->where('failed_at', '<', $date('failed_jobs'))->delete(),
            'takvim günü' => DB::table('work_calendar_days')->where('date', '<', $date('work_calendar')->toDateString())->delete()
                + DB::table('work_calendar_intervals')->where('date', '<', $date('work_calendar')->toDateString())->delete(),
            'hatalı İK mesajı' => DB::table('hr_failed_messages')->whereNotNull('alerted_at')->where('alerted_at', '<', $date('hr_failed_messages'))->delete(),
            'talep görüntüleme' => DB::table('ticket_views')->where('last_viewed_at', '<', $date('ticket_views'))->delete(),
        ];

        $this->components->info('Temizlendi · '.collect($removed)->map(fn (int $count, string $what): string => number_format($count, 0, ',', '.')." {$what}")->implode(' · '));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\ActiveStatusEnum;
use App\Enums\SystemCheckEnum;
use App\Models\Employee;
use App\Services\LeaverService;
use App\Services\OrgUnitService;
use App\Services\SystemHealth;
use App\Services\WorkCalendarService;
use App\Support\SystemAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Every five minutes while personnel comes from Kafka: HR sends no message
 * on the day after someone's exit date, so their record is closed here;
 * then leavers are handled (account off, open work back to the pool),
 * teams linked to HR units get their current members, old
 * inbox rows are pruned and the system alert recipients are told about
 * messages that could not be processed.
 */
class MaintainPersonnelCommand extends Command
{
    protected $signature = 'hr:maintain-personnel';

    protected $description = 'Çıkış tarihi geçen personeli pasife alır, ayrılanları işler, eski Kafka kayıtlarını temizler';

    public function handle(LeaverService $leavers, OrgUnitService $units): int
    {
        return SystemHealth::watch(SystemCheckEnum::PersonnelUpkeep, fn (): int => $this->maintain($leavers, $units));
    }

    private function maintain(LeaverService $leavers, OrgUnitService $units): int
    {
        $expired = Employee::query()
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->whereNotNull('exit_date')
            ->whereDate('exit_date', '<', today())
            ->update(['status' => ActiveStatusEnum::INACTIVE, 'updated_at' => now()]);

        $result = $leavers->handle();
        rescue(fn () => $units->syncAllTeams());
        // People on leave with work in hand (HR's work calendar).
        rescue(fn () => app(WorkCalendarService::class)->reportLeaveWithWork());

        $pruned = DB::table('hr_inbox_messages')
            ->where('processed_at', '<', now()->subDays(max(1, (int) config('hr.kafka.inbox_days'))))
            ->delete();

        $alerted = $this->alertFailedMessages();

        $this->components->info("Çıkışı geçen: {$expired} · hesabı kapanan: {$result['accounts']} · havuza dönen talep: {$result['tickets']} · silinen eski kayıt: {$pruned} · bildirilen hatalı mesaj: {$alerted}");

        return self::SUCCESS;
    }

    /**
     * Failed messages are skipped so the feed keeps flowing; without this
     * nobody would notice the person whose record stopped updating. Each
     * message is reported once, to the system alert recipients (SystemAlerts).
     */
    private function alertFailedMessages(): int
    {
        $failed = DB::table('hr_failed_messages')->whereNull('alerted_at')->orderBy('id')->get(['id', 'message_key', 'error']);

        if ($failed->isEmpty()) {
            return 0;
        }

        Log::error('İK personel akışında işlenemeyen mesaj var.', ['count' => $failed->count(), 'last_error' => $failed->last()->error]);

        SystemAlerts::send(
            __('ui.hr_failed_messages_title', ['count' => $failed->count()]),
            __('ui.hr_failed_messages_body', ['error' => Str::limit((string) $failed->last()->error, 200)]),
            __('ui.hr_failed_messages_hint'),
        );

        DB::table('hr_failed_messages')->whereIn('id', $failed->pluck('id'))->update(['alerted_at' => now()]);

        return $failed->count();
    }
}

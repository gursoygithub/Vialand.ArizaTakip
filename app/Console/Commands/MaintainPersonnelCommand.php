<?php

namespace App\Console\Commands;

use App\Enums\ActiveStatusEnum;
use App\Models\Employee;
use App\Services\LeaverService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every five minutes while personnel comes from Kafka: HR sends no message
 * on the day after someone's exit date, so their record is closed here;
 * then leavers are handled (account off, open work back to the pool) and
 * old inbox rows are pruned.
 */
class MaintainPersonnelCommand extends Command
{
    protected $signature = 'hr:maintain-personnel';

    protected $description = 'Çıkış tarihi geçen personeli pasife alır, ayrılanları işler, eski Kafka kayıtlarını temizler';

    public function handle(LeaverService $leavers): int
    {
        $expired = Employee::query()
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->whereNotNull('exit_date')
            ->whereDate('exit_date', '<', today())
            ->update(['status' => ActiveStatusEnum::INACTIVE, 'updated_at' => now()]);

        $result = $leavers->handle();

        $pruned = DB::table('hr_inbox_messages')
            ->where('processed_at', '<', now()->subDays(max(1, (int) config('hr.kafka.inbox_days'))))
            ->delete();

        $this->components->info("Çıkışı geçen: {$expired} · hesabı kapanan: {$result['accounts']} · havuza dönen talep: {$result['tickets']} · silinen eski kayıt: {$pruned}");

        return self::SUCCESS;
    }
}

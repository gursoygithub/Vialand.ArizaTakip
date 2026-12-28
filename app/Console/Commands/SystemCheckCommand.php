<?php

namespace App\Console\Commands;

use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Illuminate\Console\Command;

/**
 * Every five minutes: tries mail, file storage and the personnel feed, then
 * tells the system alert recipients what stopped or works again.
 */
class SystemCheckCommand extends Command
{
    protected $signature = 'system:check';

    protected $description = 'Arka plan işlerini ve servisleri denetler; duran ya da düzelen için haber verir';

    public function handle(): int
    {
        SystemHealth::probe();
        SystemHealth::run();

        foreach (SystemHealth::statuses() as $status) {
            $this->components->twoColumnDetail(
                match ($status['level']) {
                    SystemHealth::LEVEL_OK => '<fg=green>✔</> ',
                    SystemHealth::LEVEL_WAITING => '<fg=gray>…</> ',
                    SystemHealth::LEVEL_RETRY => '<fg=yellow>!</> ',
                    default => '<fg=red>✖</> ',
                }.$status['check']->label(),
                $status['state'].($status['reason'] ? ' · '.$status['reason'] : ''),
            );
        }

        $this->components->twoColumnDetail('Uyarı alacaklar', SystemAlerts::recipients()->pluck('name')->implode(', ') ?: '-');

        return self::SUCCESS;
    }
}

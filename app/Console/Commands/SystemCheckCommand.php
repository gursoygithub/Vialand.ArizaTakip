<?php

namespace App\Console\Commands;

use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Illuminate\Console\Command;

/**
 * Every minute: tries the services that are due (SystemHealth::probe), then
 * tells the system alert recipients what stopped or works again. By hand it
 * tries them all.
 */
class SystemCheckCommand extends Command
{
    protected $signature = 'system:check {--due : Yalnızca sırası gelen servisleri dener (zamanlayıcı)}';

    protected $description = 'Arka plan işlerini ve servisleri denetler; duran ya da düzelen için haber verir';

    public function handle(): int
    {
        SystemHealth::probe(onlyDue: (bool) $this->option('due'));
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

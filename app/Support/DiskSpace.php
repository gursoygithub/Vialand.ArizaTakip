<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Room on the disk the site runs from (the project folder sits on the
 * host's disk). A full disk stops MySQL and every site on the server, as
 * on 17.12.2026: the deploy warns early and refuses when it is nearly full,
 * and the administrators hear before that.
 */
class DiskSpace
{
    public const WARN_PERCENT = 85;

    public const ALERT_PERCENT = 90;

    public const STOP_PERCENT = 95;

    /**
     * @return array{percent: int, free_gb: float, total_gb: float}
     */
    public static function usage(?string $path = null): array
    {
        $path ??= base_path();
        $total = (float) @disk_total_space($path);
        $free = (float) @disk_free_space($path);

        return [
            'percent' => $total > 0 ? (int) round(($total - $free) / $total * 100) : 0,
            'free_gb' => round($free / 1024 ** 3, 1),
            'total_gb' => round($total / 1024 ** 3, 1),
        ];
    }

    /**
     * Hourly: past the alert line the administrators hear, once a day.
     */
    public static function alertIfLow(?array $usage = null): bool
    {
        $usage ??= self::usage();

        if ($usage['percent'] < self::ALERT_PERCENT || ! rescue(fn (): bool => Cache::add('disk-space-alerted', true, now()->addDay()), true, false)) {
            return false;
        }

        SystemAlerts::send(
            __('ui.disk_alert_title', ['percent' => $usage['percent']]),
            __('ui.disk_alert_body', ['percent' => $usage['percent'], 'free' => $usage['free_gb'], 'total' => $usage['total_gb']]),
            __('ui.disk_alert_hint'),
        );

        return true;
    }
}

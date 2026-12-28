<?php

namespace App\Support;

/**
 * Room on the disk the site runs from (the project folder sits on the
 * host's disk). A full disk stops MySQL and every site on the server, as
 * on 17.12.2026: the deploy warns early and refuses when it is nearly full,
 * and the administrators hear before that (App\Services\SystemHealth).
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
}

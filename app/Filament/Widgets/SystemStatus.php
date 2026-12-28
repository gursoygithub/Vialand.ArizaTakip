<?php

namespace App\Filament\Widgets;

use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Filament\Widgets\Widget;

/**
 * What App\Services\SystemHealth sees, live. Exactly for those who also get
 * its mails (SystemAlerts::PERMISSION), so it is not a box on the Roller
 * screen. Last on the page: a problem also rings the bell.
 */
class SystemStatus extends Widget
{
    protected static ?int $sort = 6;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static string $view = 'filament.widgets.system-status';

    public static function canView(): bool
    {
        return auth()->user()?->can(SystemAlerts::PERMISSION) ?? false;
    }

    /**
     * Filament would answer an open page with a 403 window once the right is
     * taken away; the card empties itself and stops asking instead.
     */
    public function hydrateCanAuthorizeAccess(): void {}

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if (! static::canView()) {
            return ['visible' => false];
        }

        $statuses = rescue(fn () => SystemHealth::statuses(), collect());

        return ['visible' => true, 'statuses' => $statuses, 'broken' => $statuses->where('broken', true)];
    }
}

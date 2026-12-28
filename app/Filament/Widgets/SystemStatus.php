<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\SystemStatus as SystemStatusPage;
use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Filament\Widgets\Widget;

/**
 * One live line on the dashboard: all well, or what is wrong. Details are on
 * Pages\SystemStatus. Exactly for those who also get the mails
 * (SystemAlerts::PERMISSION), so it is not a box on the Roller screen.
 */
class SystemStatus extends Widget
{
    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static string $view = 'filament.widgets.system-status';

    public static function canView(): bool
    {
        return auth()->user()?->can(SystemAlerts::PERMISSION) ?? false;
    }

    /**
     * Filament would answer an open page with a 403 window once the right is
     * taken away; the line empties itself and stops asking instead.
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

        return [
            'visible' => true,
            'summary' => SystemHealth::summary($statuses),
            'broken' => $statuses->where('level', SystemHealth::LEVEL_BAD),
            'url' => SystemStatusPage::getUrl(),
        ];
    }
}

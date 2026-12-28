<?php

namespace App\Filament\Pages;

use App\Services\SystemHealth;
use App\Support\SystemAlerts;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * Sistem › Sistem Durumu: everything App\Services\SystemHealth watches, live.
 * Exactly for those who also get its mails (SystemAlerts::PERMISSION), so it
 * is not a box on the Roller screen. The dashboard shows only one line of it
 * (Widgets\SystemStatus).
 */
class SystemStatus extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-signal';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'system-status';

    protected static string $view = 'filament.pages.system-status';

    public static function canAccess(): bool
    {
        return auth()->user()?->can(SystemAlerts::PERMISSION) ?? false;
    }

    /**
     * An open page of somebody who lost the right leaves for the dashboard.
     */
    public function hydrateCanAuthorizeAccess(): void
    {
        if (! static::canAccess()) {
            $this->redirect(Filament::getUrl() ?? '/');
        }
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('ui.system_status');
    }

    public static function getNavigationBadge(): ?string
    {
        $broken = rescue(fn (): int => SystemHealth::statuses()->where('level', SystemHealth::LEVEL_BAD)->count(), 0, false);

        return $broken > 0 ? (string) $broken : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public function getTitle(): string
    {
        return __('ui.system_status');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $statuses = rescue(fn () => SystemHealth::statuses(), collect());

        return [
            'summary' => SystemHealth::summary($statuses),
            'groups' => $statuses->groupBy(fn (array $status): string => $status['check']->group()),
            'broken' => $statuses->where('level', SystemHealth::LEVEL_BAD),
            'recipients' => SystemAlerts::recipients()->pluck('name'),
        ];
    }
}

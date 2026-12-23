<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\TeamPerformanceReport;
use App\Filament\Resources\TeamTicketResource;
use App\Support\MyWork;
use Filament\Widgets\Widget;

/**
 * Top of the dashboard, for everybody: greeting, "Yeni Talep" and what
 * waits for this person. A tile narrows the list below to its group. Only
 * the person's own work, so it is not a box on the Roller screen.
 */
class DashboardWelcome extends Widget
{
    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static string $view = 'filament.widgets.dashboard-welcome';

    public static function canView(): bool
    {
        return auth()->check();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $counts = (new MyWork($user))->counts();
        $hour = (int) now()->format('G');

        return [
            'greeting' => match (true) {
                $hour >= 5 && $hour < 12 => __('ui.greeting_morning'),
                $hour >= 12 && $hour < 18 => __('ui.greeting_day'),
                default => __('ui.greeting_evening'),
            },
            'name' => self::firstName((string) ($user->employee?->name ?? $user->name)),
            'date' => now()->translatedFormat('j F Y, l'),
            'counts' => $counts,
            // The pool belongs to the whole team, not to this person.
            'waiting' => array_sum($counts) - $counts[MyWork::POOL],
            'createUrl' => TeamTicketResource::canCreate() ? TeamTicketResource::getUrl('create') : null,
            'reportUrl' => TeamPerformanceReport::canAccess() ? TeamPerformanceReport::getUrl() : null,
        ];
    }

    /**
     * HR writes names in capitals: "İPEK NAZ KAYA" → "İpek".
     */
    public static function firstName(string $name): string
    {
        $first = mb_strtolower(strtr(preg_split('/\s+/u', trim($name))[0] ?? '', ['I' => 'ı', 'İ' => 'i']));
        $initial = mb_substr($first, 0, 1);

        return ($initial === 'i' ? 'İ' : mb_strtoupper($initial)).mb_substr($first, 1);
    }
}

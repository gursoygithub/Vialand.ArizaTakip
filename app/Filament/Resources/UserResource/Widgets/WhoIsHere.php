<?php

namespace App\Filament\Resources\UserResource\Widgets;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

/**
 * Above the user list: who is here now and how many came today and this
 * week. Counts the same accounts the list shows this viewer.
 */
class WhoIsHere extends Widget
{
    /** Faces shown before "+N". */
    private const FACES = 12;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static string $view = 'filament.resources.users.who-is-here';

    public static function canView(): bool
    {
        return UserResource::canViewAny();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $online = UserResource::getEloquentQuery()->online()->orderByDesc('last_seen_at')->limit(self::FACES)->get();
        $onlineCount = $online->count() < self::FACES ? $online->count() : UserResource::getEloquentQuery()->online()->count();

        return [
            'online' => $online->map(fn (User $user): array => [
                'user' => $user,
                'url' => UserResource::canView($user) ? UserResource::getUrl('view', ['record' => $user]) : null,
            ]),
            'onlineCount' => $onlineCount,
            'more' => $onlineCount - $online->count(),
            'today' => UserResource::getEloquentQuery()->where('last_seen_at', '>=', Carbon::today())->count(),
            'week' => UserResource::getEloquentQuery()->where('last_seen_at', '>=', Carbon::today()->subDays(6))->count(),
            'total' => UserResource::getEloquentQuery()->count(),
        ];
    }
}

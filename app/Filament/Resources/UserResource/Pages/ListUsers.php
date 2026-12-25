<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\UserStatusEnum;
use App\Filament\Concerns\RevealsPhone;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Widgets\WhoIsHere;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Accounts open by themselves at the first sign-in, so there is no create.
 */
class ListUsers extends ListRecords
{
    use RevealsPhone;

    protected static string $resource = UserResource::class;

    protected function getHeaderWidgets(): array
    {
        return [WhoIsHere::class];
    }

    public function getHeaderWidgetsColumns(): int|string|array
    {
        return 1;
    }

    /**
     * Every tab narrows the list itself, so no tab shows more than "Tümü".
     */
    public function getTabs(): array
    {
        $tab = fn (string $label, string $icon, \Closure $narrow): Tab => Tab::make($label)
            ->icon($icon)
            ->badge(fn (): int => $narrow(UserResource::getEloquentQuery())->count())
            ->modifyQueryUsing($narrow);

        return [
            'all' => $tab(__('ui.all'), 'heroicon-o-users', fn (Builder $query): Builder => $query),
            'online' => $tab(__('ui.users_tab_online'), 'heroicon-o-signal', fn (Builder $query): Builder => $query->online())
                ->badgeColor('success'),
            'today' => $tab(__('ui.users_seen_today'), 'heroicon-o-sun', fn (Builder $query): Builder => $query->where('last_seen_at', '>=', Carbon::today())),
            'never' => $tab(__('ui.users_tab_never'), 'heroicon-o-moon', fn (Builder $query): Builder => $query->whereNull('last_seen_at'))
                ->badgeColor('gray'),
            'inactive' => $tab(__('ui.inactive'), 'heroicon-o-no-symbol', fn (Builder $query): Builder => $query->where('status', '!=', UserStatusEnum::ACTIVE))
                ->badgeColor('danger'),
        ];
    }
}

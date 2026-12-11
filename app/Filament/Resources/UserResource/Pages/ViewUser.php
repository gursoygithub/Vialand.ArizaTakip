<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Actions;
use Filament\Infolists;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Card::make(__('ui.profile'))
                    ->icon('heroicon-o-user-circle')
                    ->description(__('ui.user_profile_information'))
                    ->columns(3)
                    ->compact()
                    ->schema([
                        TextEntry::make('name')
                            ->label(__('ui.name'))
                            ->helperText(fn($record): ?string => $record->title ?? '-')
                            ->icon('heroicon-o-user')
                            ->size('lg')
                            ->weight('bold')
                            ->copyable()
                            ->copyMessage(__('ui.copied')),

                        TextEntry::make('email')
                            ->label(__('ui.email'))
                            ->icon('heroicon-o-envelope')
                            ->copyable()
                            ->copyMessage(__('ui.copied')),

                        TextEntry::make('phone')
                            ->label(__('ui.phone'))
                            ->icon('heroicon-o-phone')
                            ->placeholder('—')
                            ->copyable()
                            ->copyMessage(__('ui.copied')),
                    ]),

                Infolists\Components\Card::make(__('ui.account_information'))
                    ->icon('heroicon-o-shield-check')
                    ->description(__('ui.user_account_status_details'))
                    ->columns(3)
                    ->compact()
                    ->schema([
                        TextEntry::make('roles.name')
                            ->label(__('ui.roles'))
                            ->badge()
                            ->separator(',')
                            ->placeholder(__('ui.no_roles_assigned'))
                            ->icon('heroicon-o-shield-exclamation'),
                    ]),

                Infolists\Components\Card::make(__('ui.activity'))
                    ->icon('heroicon-o-clock')
                    ->description(__('ui.user_activity_timestamps'))
                    ->columns(4)
                    ->compact()
                    ->schema([
                        TextEntry::make('created_at')
                            ->label(__('ui.joined'))
                            ->badge()
                            ->color('primary')
                            ->icon('heroicon-o-calendar-days')
                            ->dateTime('d/m/Y H:i')
                            ->since(),

                    ]),


            ]);
    }
}

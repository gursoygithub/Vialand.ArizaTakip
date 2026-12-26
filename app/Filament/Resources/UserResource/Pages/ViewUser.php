<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\UserStatusEnum;
use App\Filament\Concerns\RevealsPhone;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\AccountAccess;
use App\Services\RoleGrants;
use Filament\Actions;
use Filament\Infolists\Components\ViewEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewUser extends ViewRecord
{
    use RevealsPhone;

    protected static string $resource = UserResource::class;

    public function getTitle(): string
    {
        return (string) $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        $admin = fn (): bool => (bool) auth()->user()?->hasRole(RoleGrants::superAdminRole());

        return [
            Actions\Action::make('closeAccess')
                ->label(__('ui.access_close'))
                ->icon('heroicon-o-lock-closed')
                ->color('danger')
                ->visible(fn (User $record): bool => $admin() && $record->status === UserStatusEnum::ACTIVE)
                ->authorize($admin)
                ->requiresConfirmation()
                ->modalDescription(__('ui.access_close_help'))
                ->action(function (User $record): void {
                    $record->forceFill(['status' => UserStatusEnum::SUSPENDED, 'left_at' => null])->save();
                    Notification::make()->success()->title(__('ui.access_closed_done'))->send();
                }),
            Actions\Action::make('openAccess')
                ->label(__('ui.access_open'))
                ->icon('heroicon-o-lock-open')
                ->color('success')
                ->visible(fn (User $record): bool => $admin() && $record->status !== UserStatusEnum::ACTIVE)
                ->authorize($admin)
                ->requiresConfirmation()
                ->modalDescription(__('ui.access_open_help'))
                ->action(function (User $record): void {
                    $access = app(AccountAccess::class);

                    if ($access->hasLeft($record) || $access->namesakesLeft($record)) {
                        Notification::make()->danger()->title(__('ui.access_open_left'))->persistent()->send();

                        return;
                    }

                    $record->forceFill(['status' => UserStatusEnum::ACTIVE, 'left_at' => null])->save();
                    Notification::make()->success()->title(__('ui.access_opened_done'))->send();
                }),
            Actions\EditAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            ViewEntry::make('profile')
                ->view('filament.resources.users.profile')
                ->columnSpanFull(),
        ]);
    }
}

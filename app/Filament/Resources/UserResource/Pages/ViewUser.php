<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Concerns\RevealsPhone;
use App\Filament\Resources\UserResource;
use Filament\Actions;
use Filament\Infolists\Components\ViewEntry;
use Filament\Infolists\Infolist;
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
        return [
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

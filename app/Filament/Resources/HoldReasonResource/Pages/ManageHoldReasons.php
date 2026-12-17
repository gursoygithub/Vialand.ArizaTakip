<?php

namespace App\Filament\Resources\HoldReasonResource\Pages;

use App\Filament\Resources\HoldReasonResource;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManageHoldReasons extends ManageRecords
{
    protected static string $resource = HoldReasonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}

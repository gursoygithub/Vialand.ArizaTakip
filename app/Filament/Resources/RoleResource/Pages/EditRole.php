<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Concerns\ChecksRoleGrants;
use App\Filament\Resources\RoleResource;
use BezhanSalleh\FilamentShield\Resources\RoleResource\Pages\EditRole as ShieldEditRole;

class EditRole extends ShieldEditRole
{
    use ChecksRoleGrants;

    protected static string $resource = RoleResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->checkedRoleData(parent::mutateFormDataBeforeSave($data));
    }
}

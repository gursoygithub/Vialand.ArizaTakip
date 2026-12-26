<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Concerns\ChecksRoleGrants;
use App\Filament\Resources\RoleResource;
use BezhanSalleh\FilamentShield\Resources\RoleResource\Pages\CreateRole as ShieldCreateRole;

class CreateRole extends ShieldCreateRole
{
    use ChecksRoleGrants;

    protected static string $resource = RoleResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->checkedRoleData(parent::mutateFormDataBeforeCreate($data));
    }
}

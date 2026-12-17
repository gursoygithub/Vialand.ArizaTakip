<?php

namespace App\Filament\Resources;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\RoleResource as ShieldRoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Forms;
use Filament\Forms\Components\Component;

/**
 * Kullanıcı Yönetimi › Roller: Shield's screen, with the special rights in
 * plain Turkish (what each one lets somebody do) instead of their codes.
 * Having it here makes Shield skip its own copy.
 */
class RoleResource extends ShieldRoleResource
{
    /**
     * @return array<string, string>
     */
    public static function getCustomPermissionOptions(): ?array
    {
        return FilamentShield::getCustomPermissions()
            ->mapWithKeys(fn (string $permission): array => [$permission => self::permissionLabel($permission)])
            ->sort()
            ->all();
    }

    public static function getTabFormComponentForCustomPermissions(): Component
    {
        $options = static::getCustomPermissionOptions();

        return Forms\Components\Tabs\Tab::make('custom')
            ->label(__('ui.special_permissions'))
            ->visible(fn (): bool => (bool) Utils::isCustomPermissionEntityEnabled() && $options !== [])
            ->badge(count($options))
            ->schema([
                static::getCheckboxListFormComponent(name: 'custom_permissions', options: $options, columns: 1)
                    ->descriptions(collect($options)->mapWithKeys(fn (string $label, string $permission): array => [
                        $permission => self::permissionHelp($permission),
                    ])->filter()->all()),
            ]);
    }

    public static function permissionLabel(string $permission): string
    {
        $key = 'ui.permission_'.str_replace(['.', '::'], '_', $permission);

        return __($key) !== $key ? __($key) : str($permission)->headline()->toString();
    }

    public static function permissionHelp(string $permission): ?string
    {
        $key = 'ui.permission_'.str_replace(['.', '::'], '_', $permission).'_help';

        return __($key) !== $key ? __($key).' ('.$permission.')' : $permission;
    }

    public static function getPages(): array
    {
        return [
            'index' => RoleResource\Pages\ListRoles::route('/'),
            'create' => RoleResource\Pages\CreateRole::route('/create'),
            'view' => RoleResource\Pages\ViewRole::route('/{record}'),
            'edit' => RoleResource\Pages\EditRole::route('/{record}/edit'),
        ];
    }
}

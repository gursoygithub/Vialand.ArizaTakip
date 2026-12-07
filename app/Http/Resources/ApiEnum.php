<?php

namespace App\Http\Resources;

use BackedEnum;
use Filament\Support\Contracts\HasLabel;

/**
 * An enum for the app: the stable value to send back and the Turkish label
 * to show.
 */
class ApiEnum
{
    /**
     * @return array{value: int|string, label: string}|null
     */
    public static function of(?BackedEnum $enum): ?array
    {
        if ($enum === null) {
            return null;
        }

        return [
            'value' => $enum->value,
            'label' => $enum instanceof HasLabel ? (string) $enum->getLabel() : (string) $enum->value,
        ];
    }

    /**
     * Every case of an enum, for pickers.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<int, array{value: int|string, label: string}>
     */
    public static function options(string $enum): array
    {
        return array_map(fn (BackedEnum $case): array => self::of($case), $enum::cases());
    }
}

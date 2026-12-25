<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/**
 * Phone numbers on a page: only for holders of "Telefon numarasını görme",
 * and masked until they press "Göster". The number is sent to the browser
 * only then, so a masked page does not carry it in its source either.
 */
trait RevealsPhone
{
    public const PHONE_PERMISSION = 'view_phone';

    /** @var array<int, bool> by record id */
    #[Locked]
    public array $revealedPhones = [];

    public static function maySeePhones(): bool
    {
        return (bool) auth()->user()?->can(self::PHONE_PERMISSION);
    }

    public function togglePhone(int $recordId): void
    {
        abort_unless(self::maySeePhones(), 403);

        if (isset($this->revealedPhones[$recordId])) {
            unset($this->revealedPhones[$recordId]);
        } else {
            $this->revealedPhones[$recordId] = true;
        }
    }

    public function isPhoneRevealed(Model $record): bool
    {
        return self::maySeePhones() && isset($this->revealedPhones[(int) $record->getKey()]);
    }

    /**
     * The number, its mask, or null when the person has none.
     */
    public function phoneText(Model $record): ?string
    {
        if (blank($record->phone) || ! self::maySeePhones()) {
            return null;
        }

        return $this->isPhoneRevealed($record) ? (string) $record->phone : '••• ••• •• ••';
    }
}

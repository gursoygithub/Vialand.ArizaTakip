<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Who carries a resolution SLA breach.
 *
 * Person   — somebody held the request longer than the whole target.
 * Handover — it changed hands and nobody did: the team's.
 * Dispatch — it reached the person too late (or nobody): the team's.
 */
enum BreachAttributionEnum: string implements HasLabel
{
    case Person = 'person';
    case Handover = 'handover';
    case Dispatch = 'dispatch';

    public function getLabel(): string
    {
        return match ($this) {
            self::Person => __('ui.breach_person'),
            self::Handover => __('ui.breach_handover'),
            self::Dispatch => __('ui.breach_dispatch'),
        };
    }
}

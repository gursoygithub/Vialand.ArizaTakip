<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum TaskStatusEnum: int implements HasColor, HasIcon, HasLabel
{
    // Legacy statuses (kept for backward compat with existing records)
    case PENDING = 0;
    case COMPLETED = 1;
    case WINTER_MAINTENANCE = 2;

    // New ticket lifecycle statuses
    case OPEN = 10;
    case ASSIGNED = 11;
    case IN_PROGRESS = 12;
    case RESOLVED = 13;
    case CLOSED = 14;
    case ON_HOLD = 15;
    case CANCELLED = 16;

    // Team-model lifecycle: supervisor rejected the request (duplicate, out of
    // scope, invalid). Terminal and excluded from performance like CANCELLED.
    case REJECTED = 17;

    // Waiting for the manager approval the type asks for: the team does not
    // see it yet and no SLA time runs.
    case PENDING_APPROVAL = 18;

    public function getLabel(): string
    {
        return match ($this) {
            self::PENDING => __('ui.pending'),
            self::COMPLETED => __('ui.completed'),
            self::WINTER_MAINTENANCE => __('ui.winter_maintenance'),
            self::OPEN => __('ui.open'),
            self::ASSIGNED => __('ui.assigned'),
            self::IN_PROGRESS => __('ui.in_progress'),
            self::RESOLVED => __('ui.resolved'),
            self::CLOSED => __('ui.closed'),
            self::ON_HOLD => __('ui.on_hold'),
            self::CANCELLED => __('ui.cancelled'),
            self::REJECTED => __('ui.rejected'),
            self::PENDING_APPROVAL => __('ui.pending_approval'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::PENDING => 'warning',
            self::COMPLETED => 'success',
            self::WINTER_MAINTENANCE => 'primary',
            self::OPEN => 'info',
            self::ASSIGNED => 'warning',
            self::IN_PROGRESS => 'primary',
            self::RESOLVED => 'success',
            self::CLOSED => 'gray',
            self::ON_HOLD => 'danger',
            self::CANCELLED => 'danger',
            self::REJECTED => 'gray',
            self::PENDING_APPROVAL => 'warning',
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::PENDING => 'heroicon-o-clock',
            self::COMPLETED => 'heroicon-o-check-circle',
            self::WINTER_MAINTENANCE => 'heroicon-o-lifebuoy',
            self::OPEN => 'heroicon-o-folder-open',
            self::ASSIGNED => 'heroicon-o-user-circle',
            self::IN_PROGRESS => 'heroicon-o-arrow-path',
            self::RESOLVED => 'heroicon-o-check-badge',
            self::CLOSED => 'heroicon-o-lock-closed',
            self::ON_HOLD => 'heroicon-o-pause-circle',
            self::CANCELLED => 'heroicon-o-x-circle',
            self::REJECTED => 'heroicon-o-no-symbol',
            self::PENDING_APPROVAL => 'heroicon-o-shield-check',
        };
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::COMPLETED, self::CLOSED, self::CANCELLED, self::REJECTED]);
    }

    public function is($status): bool
    {
        return $this === $status;
    }

    public function isNot($status): bool
    {
        return $this !== $status;
    }
}

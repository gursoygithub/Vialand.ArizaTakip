<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Why a request may wait with the clock stopped (Talep Ayarları ›
 * Bekleme Nedenleri). The code is fixed at creation: requests and holds
 * keep it, and the app sends it. Reasons are switched off, never deleted,
 * so past holds keep their name.
 *
 * @property string $code
 * @property string $name
 * @property ?string $note_hint
 * @property bool $waits_for_requester
 * @property bool $is_system
 * @property bool $is_active
 */
class HoldReason extends Model
{
    public const SYSTEM_REQUESTER = 'awaiting_requester';

    protected $fillable = ['code', 'name', 'note_hint', 'waits_for_requester', 'is_active', 'sort'];

    /**
     * Same as the table's defaults, so a new reason is usable before it is
     * read back.
     */
    protected $attributes = [
        'waits_for_requester' => false,
        'is_system' => false,
        'is_active' => true,
        'sort' => 0,
    ];

    protected function casts(): array
    {
        return [
            'waits_for_requester' => 'boolean',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (HoldReason $reason): void {
            $reason->code = filled($reason->code) ? $reason->code : self::freshCode($reason->name);
        });

        // The system reason always waits for the requester and stays on.
        static::saving(function (HoldReason $reason): void {
            if ($reason->is_system) {
                $reason->waits_for_requester = true;
                $reason->is_active = true;
            }

            if ($reason->exists && $reason->isDirty('code')) {
                $reason->code = $reason->getOriginal('code');
            }
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('name');
    }

    /**
     * The name of a reason by its code; the code itself if it is unknown.
     */
    public static function labelFor(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        return self::query()->where('code', $code)->value('name') ?? $code;
    }

    private static function freshCode(string $name): string
    {
        $base = Str::limit(Str::slug(Str::ascii($name), '_'), 24, '') ?: 'reason';
        $code = $base;

        for ($i = 2; self::query()->where('code', $code)->exists(); $i++) {
            $code = $base.'_'.$i;
        }

        return $code;
    }
}

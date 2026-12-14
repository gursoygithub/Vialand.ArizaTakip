<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Somebody (grantor) lets another person act for them: chosen rights, on
 * chosen teams of theirs, for a while. Never edited after it is given: it
 * is revoked and given again. Whether it still holds is decided live by
 * DelegationService (the grantor must still have what they gave).
 */
class Delegation extends Model
{
    use LogsActivity;

    protected $fillable = [
        'grantor_employee_id',
        'created_by_user_id',
        'delegate_employee_id',
        'rights',
        'notify_mode',
        'starts_at',
        'ends_at',
        'note',
        'revoked_at',
        'revoked_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'rights' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * The person whose rights are lent (an HR record, so also somebody who
     * never logged in).
     */
    public function grantor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'grantor_employee_id');
    }

    /**
     * Who entered it: the grantor, or a manager acting for them.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'delegate_employee_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'delegation_team');
    }

    /**
     * In force right now.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * In force or still to start: what counts towards the limit.
     */
    public function scopeNotOver(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * active, upcoming, ended or revoked.
     */
    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->ends_at !== null && $this->ends_at->isPast() => 'ended',
            $this->starts_at->isFuture() => 'upcoming',
            default => 'active',
        };
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->useLogName('delegations');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketStatusHistory extends Model
{
    // Auto-managed timestamps; history rows are never edited.
    public $timestamps = true;

    protected $fillable = [
        'ticket_id',
        'from_status',
        'to_status',
        'changed_by',
        'note',
        'on_behalf_of_user_id',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'from_status' => \App\Enums\TaskStatusEnum::class,
        'to_status'   => \App\Enums\TaskStatusEnum::class,
        'created_at'  => 'datetime',
        'updated_at'  => 'datetime',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function onBehalfOf()
    {
        return $this->belongsTo(User::class, 'on_behalf_of_user_id');
    }

    /**
     * "Ali Veli" or, for a delegate, "Ali Veli (Ayşe Kaya adına)".
     */
    public function byLabel(): ?string
    {
        $name = fn (?User $user): ?string => $user?->employee?->name ?? $user?->name;
        $by = $name($this->changedBy);

        return $by !== null && $this->onBehalfOf !== null
            ? __('ui.history_on_behalf', ['name' => $by, 'for' => $name($this->onBehalfOf)])
            : $by;
    }

    protected static function booted(): void
    {
        static::creating(function (TicketStatusHistory $history) {
            if (empty($history->created_at)) {
                $history->created_at = now();
            }

            // A delegate's step is recorded in the name of the supervisor.
            if ($history->changed_by !== null && $history->on_behalf_of_user_id === null
                && ($actor = User::find($history->changed_by)) !== null
                && ($team = Ticket::query()->find($history->ticket_id)?->team) !== null) {
                $history->on_behalf_of_user_id = app(\App\Services\DelegationService::class)->actingFor($actor, $team)?->id;
            }
        });
    }
}

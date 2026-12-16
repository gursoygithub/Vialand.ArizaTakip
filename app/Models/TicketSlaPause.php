<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pause of an SLA cycle (on hold, or awaiting the requester) as a period,
 * so a person's time can be counted on their own working hours.
 */
class TicketSlaPause extends Model
{
    public $timestamps = false;

    protected $fillable = ['ticket_sla_cycle_id', 'kind', 'started_at', 'ended_at'];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(TicketSlaCycle::class, 'ticket_sla_cycle_id');
    }
}

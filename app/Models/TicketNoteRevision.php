<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An earlier wording of a note its author corrected.
 */
class TicketNoteRevision extends Model
{
    public $timestamps = false;

    protected $fillable = ['ticket_status_history_id', 'note', 'replaced_at'];

    protected function casts(): array
    {
        return ['replaced_at' => 'immutable_datetime'];
    }

    public function history(): BelongsTo
    {
        return $this->belongsTo(TicketStatusHistory::class, 'ticket_status_history_id');
    }
}

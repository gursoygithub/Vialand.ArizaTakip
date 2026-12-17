<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Somebody who may decide an approval level: an HR person (employee) or,
 * for administrators without an HR record, a panel account (user).
 */
class TicketApprovalCandidate extends Model
{
    public $timestamps = false;

    protected $fillable = ['ticket_approval_id', 'employee_id', 'user_id'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

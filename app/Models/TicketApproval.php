<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One level of manager approval on a request, with who may decide it.
 *
 * @property int $level
 * @property string $status pending, approved, declined, cancelled
 * @property string $source hr (the requester's HR managers), fallback (approvers of last resort), admin
 */
class TicketApproval extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const SOURCE_HR = 'hr';

    public const SOURCE_FALLBACK = 'fallback';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = ['ticket_id', 'level', 'status', 'source', 'decided_by', 'on_behalf_of_employee_id', 'overridden', 'note', 'decided_at', 'reminded_at'];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'overridden' => 'boolean',
            'decided_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(TicketApprovalCandidate::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'on_behalf_of_employee_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}

<?php

namespace App\Models;

use App\Enums\TaskStatusEnum;
use App\Services\DelegationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TicketStatusHistory extends Model
{
    /**
     * CC people added or removed (kind); status rows and notes have none.
     */
    public const KIND_WATCHERS = 'watchers';

    /**
     * A manager approval level decided (the request keeps waiting).
     */
    public const KIND_APPROVAL = 'approval';

    /**
     * Moved to another team (the note starts with "Old → New").
     */
    public const KIND_TRANSFER = 'transfer';

    /**
     * Back to the team's pool ("Havuza Bırak", a leaver's requests).
     */
    public const KIND_POOL = 'pool';

    // Auto-managed timestamps; only a note's text may be corrected by its
    // author for a short while (edited_at, revisions).
    public $timestamps = true;

    protected $fillable = [
        'ticket_id',
        'from_status',
        'to_status',
        'changed_by',
        'note',
        'kind',
        'on_behalf_of_employee_id',
        'parent_id',
        'edited_at',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'from_status' => TaskStatusEnum::class,
        'to_status' => TaskStatusEnum::class,
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'edited_at' => 'datetime',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    /**
     * The note this one answers (one level: answers are never answered).
     */
    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(self::class, 'parent_id')->oldest('id');
    }

    public function revisions()
    {
        return $this->hasMany(TicketNoteRevision::class)->oldest('id');
    }

    /**
     * A note somebody wrote ("Not Ekle" or an answer), not a step.
     */
    public function isComment(): bool
    {
        return $this->kind === null && $this->from_status !== null && $this->from_status === $this->to_status;
    }

    /**
     * The row of a step into "Beklemede": the question an answer goes under.
     */
    public function isHold(): bool
    {
        return $this->kind === null && $this->to_status === TaskStatusEnum::ON_HOLD && $this->from_status !== TaskStatusEnum::ON_HOLD;
    }

    /**
     * The same as isComment(), in a query.
     */
    public function scopeComments(Builder $query): Builder
    {
        return $query->whereNull('kind')->whereNotNull('from_status')->whereColumn('from_status', 'to_status');
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /**
     * The supervisor a delegate acted for.
     */
    public function onBehalfOf()
    {
        return $this->belongsTo(Employee::class, 'on_behalf_of_employee_id');
    }

    /**
     * "Ali Veli" or, for a delegate, "Ali Veli (Ayşe Kaya adına)".
     */
    public function byLabel(): ?string
    {
        $by = $this->changedBy?->employee?->name ?? $this->changedBy?->name;

        return $by !== null && $this->onBehalfOf !== null
            ? __('ui.history_on_behalf', ['name' => $by, 'for' => $this->onBehalfOf->name])
            : $by;
    }

    protected static function booted(): void
    {
        static::creating(function (TicketStatusHistory $history) {
            if (empty($history->created_at)) {
                $history->created_at = now();
            }

            // A delegate's step is recorded in the name of the supervisor.
            if ($history->changed_by !== null && $history->on_behalf_of_employee_id === null
                && ($actor = User::find($history->changed_by)) !== null
                && ($team = Ticket::query()->find($history->ticket_id)?->team) !== null) {
                $history->on_behalf_of_employee_id = app(DelegationService::class)->actingFor($actor, $team)?->id;
            }
        });
    }
}

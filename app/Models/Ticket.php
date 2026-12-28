<?php

namespace App\Models;

use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Enums\TaskTypeEnum;
use App\Services\ApprovalService;
use App\Services\DelegationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Ticket extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, LogsActivity, Notifiable, SoftDeletes;

    protected $table = 'tickets';

    protected $fillable = [
        'ticket_no',
        'title',
        'description',
        'ticket_type_id',
        'team_id',
        'custom_fields',
        'custom_field_labels',
        'approval_levels',
        'user_id',
        'area_id',
        'sub_area_id',
        'type_id',
        'priority',
        'status',
        'employee_id',
        'task_date',
        'resolution_notes',
        'reopen_reason',
        'reopened_by',
        'reopened_at',
        'sla_deadline',
        'sla_breached',
        'assigned_at',
        'resolved_at',
        'closed_at',
        'closed_by',
        'on_hold_since',
        'total_on_hold_minutes',
        'hold_reason',
        'closure_reason',
        'auto_close_at',
        'reopen_until',
        'created_by',
        'updated_by',
        'deleted_by',
        'updated_at',
    ];

    protected $casts = [
        'task_date' => 'date',
        'sla_deadline' => 'datetime',
        'assigned_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'on_hold_since' => 'datetime',
        'total_on_hold_minutes' => 'integer',
        'reopened_at' => 'datetime',
        'sla_breached' => 'boolean',
        'custom_fields' => 'array',
        'custom_field_labels' => 'array',
        'approval_levels' => 'integer',
        'auto_close_at' => 'datetime',
        'reopen_until' => 'datetime',
        'type_id' => TaskTypeEnum::class,
        'status' => TaskStatusEnum::class,
        'priority' => TaskPriorityEnum::class,
    ];

    // --- Relationships ---

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    /**
     * Manager approval steps, level by level.
     */
    public function approvals(): HasMany
    {
        return $this->hasMany(TicketApproval::class)->orderBy('level');
    }

    /**
     * Why the request waits now (code kept on the request).
     */
    /**
     * The resolution note while it stands: after "Çözülmedi" or a reopening
     * the old one is history (Hareketler), not the request's current answer.
     */
    public function currentResolutionNote(): ?string
    {
        return in_array($this->status, [TaskStatusEnum::RESOLVED, TaskStatusEnum::CLOSED], true) && filled($this->resolution_notes)
            ? $this->resolution_notes
            : null;
    }

    /**
     * The history row of the hold the request is in now, if any.
     */
    public function currentHoldEntry(): ?TicketStatusHistory
    {
        if ($this->status !== TaskStatusEnum::ON_HOLD) {
            return null;
        }

        return $this->statusHistories()
            ->reorder()
            ->whereNull('kind')
            ->where('to_status', TaskStatusEnum::ON_HOLD->value)
            ->where('from_status', '!=', TaskStatusEnum::ON_HOLD->value)
            ->latest('id')
            ->first();
    }

    public function holdReason(): BelongsTo
    {
        return $this->belongsTo(HoldReason::class, 'hold_reason', 'code');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Picked when resolving; kept even after the type removes the topic.
     */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(TicketTopic::class, 'topic_id')->withTrashed();
    }

    /**
     * Not finished yet: still worked on, or solved and waiting for the
     * requester (who may send it back).
     *
     * @return array<int, TaskStatusEnum>
     */
    public static function unfinishedStatuses(): array
    {
        return [TaskStatusEnum::OPEN, TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD, TaskStatusEnum::RESOLVED];
    }

    /**
     * Still being worked on: the only statuses in which SLA time runs.
     */
    public function isLive(): bool
    {
        return in_array($this->status, [
            TaskStatusEnum::OPEN,
            TaskStatusEnum::ASSIGNED,
            TaskStatusEnum::IN_PROGRESS,
            TaskStatusEnum::ON_HOLD,
        ], true);
    }

    /**
     * Past the deadline in a way that counts: not on cancelled, rejected or
     * exempted requests.
     */
    public function scopeSlaBreached(Builder $query, bool $breached = true): Builder
    {
        $late = fn (Builder $q) => $q
            ->where('sla_breached', true)
            ->whereNotIn('status', [TaskStatusEnum::CANCELLED, TaskStatusEnum::REJECTED])
            ->whereDoesntHave('currentCycle', fn ($cycle) => $cycle->where('exempted', true));

        return $breached ? $query->where($late) : $query->whereNot($late);
    }

    public function slaCycles(): HasMany
    {
        return $this->hasMany(TicketSlaCycle::class)->orderBy('cycle_no');
    }

    public function currentCycle(): HasOne
    {
        return $this->hasOne(TicketSlaCycle::class)->ofMany('cycle_no', 'max');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TicketAssignment::class)->orderBy('started_at');
    }

    /**
     * People kept informed on the request (CC).
     */
    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'ticket_watchers')
            ->withPivot('added_by')
            ->withTimestamps();
    }

    public function isWatchedBy(?User $user): bool
    {
        $employeeIds = $user?->employeeIds() ?? [];

        return $employeeIds !== [] && $this->watchers()->whereKey($employeeIds)->exists();
    }

    public function currentAssignment(): HasOne
    {
        return $this->hasOne(TicketAssignment::class)->ofMany(['id' => 'max'], fn ($query) => $query->whereNull('ended_at'));
    }

    /**
     * Absolute link to the request's page in the panel. Use this in every
     * notification, mail and push instead of building the path by hand.
     */
    public const SECTION_ACTIVITY = 'talep-hareketler';

    public const SECTION_APPROVAL = 'talep-onay';

    public const SECTION_SLA = 'talep-sla';

    /**
     * One row of "Hareketler" (a note or a step) on the request page.
     */
    public static function noteAnchor(int $historyId): string
    {
        return 'not-'.$historyId;
    }

    /**
     * The request page; with a section, opened at that part of it
     * ("Hareketler", "Yönetici Onayı", "SLA").
     */
    public function panelUrl(?string $section = null): string
    {
        return url('/requests/'.$this->id).($section !== null ? '#'.$section : '');
    }

    /**
     * Created through the type/team model. Rows from the old system (no
     * team) stay in the table as an archive but are never shown or changed.
     */
    public function usesTeamWorkflow(): bool
    {
        return $this->team_id !== null;
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function area()
    {
        return $this->belongsTo(Area::class, 'area_id')
            ->with(['company', 'subAreas']);
    }

    public function subArea()
    {
        return $this->belongsTo(SubArea::class, 'sub_area_id');
    }

    public function statusHistories()
    {
        return $this->hasMany(TicketStatusHistory::class)->orderBy('created_at', 'asc');
    }

    /**
     * Notes people wrote ("Not Ekle" and answers), without the steps.
     */
    public function comments(): HasMany
    {
        return $this->hasMany(TicketStatusHistory::class)->comments();
    }

    public function latestComment(): HasOne
    {
        return $this->hasOne(TicketStatusHistory::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->comments());
    }

    public function mutes()
    {
        return $this->hasMany(TicketMute::class);
    }

    public function isMutedBy(User $user): bool
    {
        return $this->mutes()->where('user_id', $user->id)->exists();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedBy()
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    // --- Media ---

    public function registerMediaCollections(): void
    {
        // The form caps uploads at 5 files via maxFiles(); the collection
        // itself isn't constrained so historical singleFile rows continue
        // to work and new tickets can attach a small batch.
        $this->addMediaCollection('task_attachments')
            ->useDisk('s3');
    }

    // --- SLA Accessors ---

    // --- Team-model visibility (agreement §7) ---

    /**
     * Team tickets the user may see. Nobody sees requests that do not concern
     * them:
     *   - tickets they opened,
     *   - tickets assigned to them now or in the past,
     *   - tickets of teams they belong to (incl. the unassigned pool),
     *   - tickets of teams they supervise,
     *   - with `ticket.view.company`: tickets opened or handled by people of
     *     their companies,
     *   - with `ticket.view.all`: every team ticket.
     */
    public function scopeVisibleInTeamWorkflow(Builder $query, ?User $user): Builder
    {
        $query->whereNotNull('team_id');

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasRole('super_admin') || $user->can('ticket.view.all')) {
            return $query;
        }

        // All HR records of the person count (they change company and get a
        // new record, but keep what they handled before).
        $employeeIds = $user->employeeIds();
        $companyIds = $user->can('ticket.view.company') ? $user->scopedCompanyIds() : [];

        return $query->where(function (Builder $q) use ($user, $employeeIds, $companyIds): void {
            $q->where('created_by', $user->id);

            if ($employeeIds !== []) {
                $q->orWhereIn('employee_id', $employeeIds)
                    ->orWhereHas('assignments', fn (Builder $a) => $a->whereIn('employee_id', $employeeIds))
                    ->orWhereIn('id', DB::table('ticket_watchers')->whereIn('employee_id', $employeeIds)->select('ticket_id'))
                    // The team sees a request only once it has passed its approval.
                    ->orWhere(fn (Builder $team) => $team->where('status', '!=', TaskStatusEnum::PENDING_APPROVAL)
                        ->where(fn (Builder $t) => $t->whereIn('team_id', DB::table('team_members')->whereIn('employee_id', $employeeIds)->select('team_id'))
                            ->orWhereIn('team_id', Team::query()->whereIn('supervisor_employee_id', $employeeIds)->select('id'))
                            ->orWhereIn('team_id', app(DelegationService::class)->delegatedTeamIds($user))));
            }

            // Approvers (and their delegates) see what they are or were asked to approve.
            $q->orWhereIn('id', app(ApprovalService::class)->involvedTicketIds($user));

            // "Yönetici müdahalesi": whoever may decide for an approver sees what waits.
            if ($user->can(ApprovalService::PERMISSION_OVERRIDE)) {
                $q->orWhere('status', TaskStatusEnum::PENDING_APPROVAL);
            }

            if ($companyIds !== []) {
                $q->orWhereHas('createdBy.employee', fn (Builder $e) => $e->whereIn('company_id', $companyIds))
                    ->orWhereHas('employee', fn (Builder $e) => $e->whereIn('company_id', $companyIds));
            }
        });
    }

    // --- Permission-aware visibility scope ---

    // --- Boot ---

    protected static function booted(): void
    {
        static::creating(function (Ticket $ticket) {
            // Only auto-fill created_by if the caller didn't set one explicitly.
            // Lets factories and admin tools provide the real author while still
            // defaulting to the authenticated user in normal flows.
            if (empty($ticket->created_by)) {
                $ticket->created_by = auth()->id();
            }

            if (empty($ticket->ticket_no)) {
                $year = now()->year;
                $count = static::withTrashed()->whereYear('created_at', $year)->count() + 1;
                $ticket->ticket_no = 'TKT-'.$year.'-'.str_pad($count, 5, '0', STR_PAD_LEFT);
            }

            if (empty($ticket->status)) {
                $ticket->status = $ticket->employee_id
                    ? TaskStatusEnum::ASSIGNED
                    : TaskStatusEnum::OPEN;
            }
        });

        static::updating(function (Ticket $ticket) {
            $ticket->updated_by = auth()->id();
        });

        static::deleting(function (Ticket $ticket) {
            $ticket->deleted_by = auth()->id();
            $ticket->save();
        });
    }

    protected static $logName = 'tickets';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->useLogName(static::$logName);
    }

    /**
     * The type's own fields as filled in. A field's name is the type's
     * current one, else the one the request was opened with; its technical
     * key is never shown to anybody.
     *
     * @return array<int, array{key: string, label: string, value: mixed}>
     */
    public function customFieldRows(): array
    {
        $current = collect($this->ticketType?->form_fields ?? [])->pluck('label', 'key');
        $rows = [];

        foreach ($this->custom_fields ?? [] as $key => $value) {
            $rows[] = [
                'key' => (string) $key,
                'label' => ($current[$key] ?? null) ?: (($this->custom_field_labels[$key] ?? null) ?: __('ui.custom_field_unnamed')),
                'value' => $value,
            ];
        }

        return $rows;
    }
}

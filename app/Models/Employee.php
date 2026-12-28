<?php

namespace App\Models;

use App\Enums\ActiveStatusEnum;
use App\Models\Concerns\HasEmailStatus;
use App\Services\LeaverService;
use App\Support\ActivityLogPrivacy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Employee extends Model
{
    use HasEmailStatus, HasFactory, LogsActivity, Notifiable, SoftDeletes;

    protected $fillable = [
        'employee_id', 'personnel_id', 'keycloak_sub', 'registration_number',
        'tc_no', 'name', 'email', 'phone',
        'status', 'title', 'profession', 'department', 'exit_date',
        'employments', 'organization_assignments', 'hr_event_at',
        'company_name', 'company_id',
        'created_by', 'updated_by', 'deleted_by',
    ];

    /** Never in an array or JSON of the record by accident. */
    protected $hidden = ['tc_no', 'phone'];

    protected $casts = [
        'status' => ActiveStatusEnum::class,
        'exit_date' => 'date',
        'employments' => 'array',
        'organization_assignments' => 'array',
    ];

    // --- İlişkiler ---

    public function tickets()
    {
        return $this->hasMany(Ticket::class, 'employee_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'email', 'email')
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->whereNotNull('username')
            ->whereNull('deleted_at');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_members')->withTimestamps();
    }

    /**
     * This record says the person works here: active, not removed, and the
     * exit date (the last working day) has not passed.
     */
    public function isWorking(): bool
    {
        return $this->status === ActiveStatusEnum::ACTIVE
            && ! $this->trashed()
            && ($this->exit_date === null || $this->exit_date->greaterThanOrEqualTo(today()));
    }

    /**
     * HR opens a new record each time someone moves to another company or
     * project, so one person can have several records (old ones inactive,
     * sometimes two active at once). The TC kimlik no stays the same, so it
     * is what makes them one person. Records stay as they are (history);
     * access, history and reports look at all of them together.
     *
     * @return array<int, int>
     */
    public function personIds(): array
    {
        if (blank($this->tc_no)) {
            return [(int) $this->getKey()];
        }

        return static::query()->where('tc_no', $this->tc_no)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Every record of the people behind these records.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    public static function personIdsOf(array $ids): array
    {
        return static::query()
            ->whereKey($ids)
            ->orWhereIn('tc_no', static::query()->whereKey($ids)->whereNotNull('tc_no')->where('tc_no', '!=', '')->select('tc_no'))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The same for every HR record of one person.
     */
    public function personKey(): string
    {
        return filled($this->tc_no) ? 'tc:'.$this->tc_no : 'id:'.$this->id;
    }

    /**
     * The panel account of this person: the one carrying the same TC (from
     * AD) first, otherwise the one with the same e-mail. Use this, not the
     * e-mail-only `user` relation, to reach the person (bell, roles).
     */
    public function panelUser(): ?User
    {
        $active = fn () => User::query()
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->whereNotNull('username')
            ->whereNull('deleted_at');

        // HR's userId is the Keycloak account: the surest link.
        if (filled($this->keycloak_sub) && ($bySub = $active()->where('keycloak_sub', $this->keycloak_sub)->first())) {
            return $bySub;
        }

        if (filled($this->tc_no) && ($byTc = $active()->where('tc_no', $this->tc_no)->first())) {
            return $byTc;
        }

        return $this->user;
    }

    /**
     * Ids of every panel account of the person (by TC or by any of their
     * records' e-mails).
     *
     * @return array<int, int>
     */
    public function personUserIds(): array
    {
        $emails = $this->personRecords()->pluck('email')->filter()->unique();

        return User::query()
            ->where(fn ($q) => $q
                ->when(filled($this->keycloak_sub), fn ($w) => $w->orWhere('keycloak_sub', $this->keycloak_sub))
                ->when(filled($this->tc_no), fn ($w) => $w->orWhere('tc_no', $this->tc_no))
                ->when($emails->isNotEmpty(), fn ($w) => $w->orWhereIn('email', $emails))
                ->when(blank($this->keycloak_sub) && blank($this->tc_no) && $emails->isEmpty(), fn ($w) => $w->whereRaw('1 = 0')))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Still works here but never signed in: only an e-mail reaches them.
     * Somebody whose account was closed has one, so hears nothing.
     */
    public function reachableByMailOnly(): bool
    {
        return filled($this->email) && $this->personUserIds() === [] && ! LeaverService::hasLeft($this);
    }

    /**
     * Every record of the same person, newest first.
     *
     * @return Collection<int, Employee>
     */
    public function personRecords(): Collection
    {
        return static::query()->with('company')->whereKey($this->personIds())->orderByDesc('status')->orderByDesc('id')->get();
    }

    /**
     * One row per person in pickers: the newest record of each TC among the
     * rows the query already allows (records without a TC stand alone).
     */
    public function scopeOnePerPerson(Builder $query): Builder
    {
        $table = $this->getTable();

        return $query->whereIn("{$table}.id", static::query()
            ->toBase()
            ->selectRaw('MAX(id)')
            ->where('status', ActiveStatusEnum::ACTIVE->value)
            ->groupByRaw($this->getConnection()->getDriverName() === 'sqlite'
                ? "COALESCE(NULLIF(tc_no, ''), 'id-' || id)"
                : "COALESCE(NULLIF(tc_no, ''), CONCAT('id-', id))"));
    }

    public function supervisedTeams(): HasMany
    {
        return $this->hasMany(Team::class, 'supervisor_employee_id');
    }

    // --- Performans ve Kayıt İzleme ---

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

    protected static $logName = 'employees';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logExcept(ActivityLogPrivacy::excluded(self::class))
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName(static::$logName);
    }
}

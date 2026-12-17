<?php

namespace App\Models;

use App\Enums\TaskPriorityEnum;
use App\Models\Concerns\RecordsAuthors;
use App\Services\SupervisorRoleService;
use App\Services\TeamClocks;
use App\Support\TeamClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A team serves exactly one ticket type. Supervisor and members may belong
 * to any company. Without a work calendar the SLA clock runs 7/24.
 */
class Team extends Model
{
    use HasFactory, LogsActivity, RecordsAuthors, SoftDeletes;

    /**
     * team_members.source: added on the Ekipler screen.
     */
    public const MEMBER_MANUAL = 'manual';

    /**
     * Comes from an HR unit the team is linked to (OrgUnitService).
     */
    public const MEMBER_HR = 'hr';

    /**
     * Added on the screen and also in a linked unit: leaves with the unit.
     */
    public const MEMBER_BOTH = 'both';

    /**
     * Suggested SLA targets for a new team, in minutes: [response, resolution],
     * keyed by TaskPriorityEnum value.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    public const DEFAULT_SLA_MINUTES = [
        1 => [240, 2880],
        2 => [120, 1440],
        3 => [60, 480],
        4 => [15, 120],
    ];

    protected $fillable = [
        'ticket_type_id',
        'name',
        'description',
        'supervisor_employee_id',
        'work_calendar_id',
        'allow_self_assign',
        'hold_alert_minutes',
        'include_sub_units',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'allow_self_assign' => 'boolean',
            'hold_alert_minutes' => 'integer',
            'is_active' => 'boolean',
            'include_sub_units' => 'boolean',
        ];
    }

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    /**
     * Whoever becomes or stops being a supervisor gets or loses the
     * "Ekip Amiri" role (SupervisorRoleService).
     */
    protected static function booted(): void
    {
        static::saved(function (Team $team): void {
            if (! $team->wasRecentlyCreated && ! $team->wasChanged(['supervisor_employee_id', 'is_active'])) {
                return;
            }

            $roles = app(SupervisorRoleService::class);
            $roles->syncEmployee($team->supervisor_employee_id);
            $roles->syncEmployee($team->getPrevious()['supervisor_employee_id'] ?? null);
        });

        static::deleted(fn (Team $team) => app(SupervisorRoleService::class)->syncEmployee($team->supervisor_employee_id));
        static::restored(fn (Team $team) => app(SupervisorRoleService::class)->syncEmployee($team->supervisor_employee_id));
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'supervisor_employee_id');
    }

    public function workCalendar(): BelongsTo
    {
        return $this->belongsTo(WorkCalendar::class);
    }

    /**
     * The team's working time now: its people's HR plans, the calendar for
     * whatever HR does not plan (see TeamClocks).
     */
    public function clock(): WorkCalendar|TeamClock|null
    {
        return app(TeamClocks::class)->for($this);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'team_members')->withTimestamps();
    }

    /**
     * HR units whose people are members of the team.
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(OrgUnit::class, 'team_org_units');
    }

    public function slaPolicies(): HasMany
    {
        return $this->hasMany(TeamSlaPolicy::class)->orderBy('priority');
    }

    /**
     * Resolve topics of the team's request type (managed on the type).
     */
    public function topics(): HasMany
    {
        return $this->hasMany(TicketTopic::class, 'ticket_type_id', 'ticket_type_id')->orderBy('sort_order')->orderBy('id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function slaPolicyFor(TaskPriorityEnum $priority): ?TeamSlaPolicy
    {
        return $this->slaPolicies->firstWhere('priority', $priority);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty()->useLogName('teams');
    }
}

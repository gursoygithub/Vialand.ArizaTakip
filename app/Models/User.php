<?php

namespace App\Models;

use App\Enums\BooleanStatusEnum;
use App\Enums\UserStatusEnum;
use App\Models\Concerns\HasEmailStatus;
use App\Services\AccountAccess;
use App\Services\MobileAccountService;
use App\Services\UserPresence;
use App\Support\ActivityLogPrivacy;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\HasDatabaseNotifications;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    use HasDatabaseNotifications;

    /** @use HasFactory<UserFactory> */
    use HasEmailStatus, HasFactory, Notifiable;

    use HasRoles;
    use LogsActivity;
    use SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'tc_no',
        'name',
        'email',
        'phone',
        'status',
        'is_manager',
        'title',
        'profession',
        'password',
        'project_id',
        'project_name',
        'created_by',
        'updated_by',
        'deleted_by',

        // ldap attributes
        'first_name',
        'last_name',
        'department',
        'office',
        'address',
        'username',
        'ldap_guid',
        'ldap_dn',
        'ldap_groups',
        'last_ldap_sync',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'tc_no',
        'phone',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatusEnum::class,
            'is_manager' => BooleanStatusEnum::class,
            'ldap_groups' => 'array',
            'last_ldap_sync' => 'datetime',
            'last_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'online_until' => 'datetime',
            'left_at' => 'datetime',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return app(AccountAccess::class)->mayEnter($this);
    }

    /**
     * A closed or deleted account loses its open sessions and devices at
     * once, whoever or whatever closed it.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user): void {
            if ($user->wasChanged('status') && $user->status !== UserStatusEnum::ACTIVE) {
                app(AccountAccess::class)->shutOut($user);
            }
        });

        static::deleted(fn (User $user) => app(AccountAccess::class)->shutOut($user));
    }

    /**
     * Accounts HR has no record for: whether these people still work here
     * cannot be told from HR (see AccountAccess::isKnownToHr()).
     */
    public function scopeUnknownToHr(Builder $query): Builder
    {
        $table = $this->getTable();

        foreach (['keycloak_sub', 'tc_no', 'employee_id', 'email'] as $column) {
            $query->whereNotExists(fn ($employees) => $employees->from('employees')
                ->whereColumn("employees.{$column}", "{$table}.{$column}")
                ->where("employees.{$column}", '!=', ''));
        }

        return $query;
    }

    /**
     * Here now (see App\Services\UserPresence).
     */
    public function isOnline(): bool
    {
        return $this->online_until?->isFuture() ?? false;
    }

    public function scopeOnline(Builder $query): Builder
    {
        return $query->where('online_until', '>', now());
    }

    public function lastSeenViaLabel(): string
    {
        return $this->last_seen_via === UserPresence::MOBILE ? __('ui.user_via_mobile') : __('ui.user_via_panel');
    }

    /**
     * "Elif Naz Şahin" → "EŞ".
     */
    public function initials(): string
    {
        $words = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $letters = mb_substr($words[0], 0, 1).(count($words) > 1 ? mb_substr(end($words), 0, 1) : '');

        return mb_strtoupper(strtr($letters, ['i' => 'İ', 'ı' => 'I']));
    }

    /**
     * The address, or null for the stand-in of somebody without one.
     */
    public function realEmail(): ?string
    {
        return blank($this->email) || str_ends_with($this->email, MobileAccountService::PLACEHOLDER_DOMAIN) ? null : $this->email;
    }

    // created_by relation
    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // updated_by relation
    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // deleted_by relation
    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    // relation with areas
    public function areas()
    {
        return $this->hasMany(Area::class, 'created_by');
    }

    // relation with sub_areas
    public function subAreas()
    {
        return $this->hasMany(SubArea::class, 'created_by');
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class, 'created_by');
    }

    public static function query()
    {
        // dont return sa user
        return parent::query()->where('username', '!=', config('app.admin.username'));
    }

    protected static $logName = 'users';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logExcept(ActivityLogPrivacy::excluded(self::class))
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName(static::$logName);
    }

    /**
     * Record ids of the person behind this account across all their HR
     * records (see Employee::personIds()); empty without a linked person.
     *
     * @return array<int, int>
     */
    public function employeeIds(): array
    {
        return $this->employee?->personIds() ?? [];
    }

    /**
     * The person behind this account: by the Keycloak account HR names
     * (employees.keycloak_sub), else by the TC kimlik no from AD (employeeID)
     * when HR has it, otherwise by e-mail. Among several HR records of the
     * person the active (and newest) one wins.
     *
     * Never eager load it (`createdBy.employee`): that runs on a blank model,
     * matches by e-mail only and so misses people whose e-mail differs in HR.
     */
    public function employee()
    {
        // HR (Kafka) names the Keycloak account of each person: the surest link.
        if (filled($this->keycloak_sub) && Employee::query()->where('keycloak_sub', $this->keycloak_sub)->exists()) {
            return $this->hasOne(Employee::class, 'keycloak_sub', 'keycloak_sub')
                ->orderByDesc('status')
                ->orderByDesc('id');
        }

        $byTc = filled($this->tc_no) && Employee::query()->where('tc_no', $this->tc_no)->exists();

        return $this->hasOne(Employee::class, $byTc ? 'tc_no' : 'email', $byTc ? 'tc_no' : 'email')
            ->orderByDesc('status')
            ->orderByDesc('id');
    }

    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(UserNotificationPreference::class);
    }

    public function fcmTokens(): HasMany
    {
        return $this->hasMany(FcmToken::class);
    }

    /**
     * Whether this user wants the given notification type on the given channel.
     * Default is true when no preference row exists.
     */
    public function wantsNotification(string $type, string $channel = 'database'): bool
    {
        $pref = $this->notificationPreferences()
            ->where('notification_type', $type)
            ->first();

        if (! $pref) {
            return true; // default opt-in
        }

        return $channel === 'mail'
            ? (bool) $pref->mail_enabled
            : (bool) $pref->database_enabled;
    }

    /**
     * Extra companies granted to this user via user_company_access.
     * Use scopedCompanyIds() in callers — this is the raw pivot relation.
     */
    public function extraCompanies(): BelongsToMany
    {
        return $this->belongsToMany(
            Company::class,
            'user_company_access',
            'user_id',
            'company_id'
        )->withPivot('granted_by')->withTimestamps();
    }

    /**
     * Company IDs this user can access. The canonical company-scoping helper.
     *
     * - Admins (ticket.view.all): []  → caller treats as "no filter".
     * - Normal users:              [own_company_id, ...extra_company_ids]
     * - Multi-company users:       [id1, id2, ...]
     *
     * Callers should use whereIn(...) when the result is non-empty.
     */
    public function scopedCompanyIds(): array
    {
        if ($this->hasPermissionTo('ticket.view.all')) {
            return [];
        }

        $ids = [];

        if ($this->employee?->company_id) {
            $ids[] = $this->employee->company_id;
        }

        $extras = DB::table('user_company_access')
            ->where('user_id', $this->id)
            ->pluck('company_id')
            ->toArray();

        return array_values(array_unique(array_merge($ids, $extras)));
    }

    /**
     * Backward-compat single-id helper.
     *
     * Returns null when:
     *   - The user is an admin (no filter), OR
     *   - The user has multi-company access (single id is ambiguous —
     *     callers in multi-company contexts should switch to scopedCompanyIds()).
     *
     * @deprecated Use scopedCompanyIds() in new code.
     */
    public function scopedCompanyId(): ?int
    {
        $ids = $this->scopedCompanyIds();
        if (empty($ids)) {
            return null;
        }

        return count($ids) === 1 ? $ids[0] : null;
    }
}

<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\User;

/**
 * What the change history (activity_log) must never hold, and what is only
 * noise there. The models leave these fields out when they log, and
 * activitylog:scrub removes them from older records.
 */
class ActivityLogPrivacy
{
    /**
     * Personal identifiers and secrets: never written to the history.
     */
    public const SENSITIVE = ['tc_no', 'password', 'remember_token'];

    /**
     * Fields that change on every HR update or sign-in without telling
     * anybody anything.
     *
     * @var array<class-string, array<int, string>>
     */
    public const NOISE = [
        Employee::class => ['created_at', 'updated_at', 'updated_by', 'hr_event_at', 'employments', 'organization_assignments'],
        User::class => ['created_at', 'updated_at', 'updated_by', 'last_ldap_sync', 'last_login_at', 'last_seen_at', 'last_seen_via', 'online_until'],
    ];

    /**
     * Every field a model leaves out of its history.
     *
     * @param  class-string  $model
     * @return array<int, string>
     */
    public static function excluded(string $model): array
    {
        return [...self::SENSITIVE, ...(self::NOISE[$model] ?? [])];
    }
}

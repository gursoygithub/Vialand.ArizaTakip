<?php

namespace App\Enums;

/**
 * What must keep working for the site to do its job, watched by
 * App\Services\SystemHealth. Texts: ui.system_check_{value}[_problem|_impact|_schedule].
 */
enum SystemCheckEnum: string
{
    case PersonnelFeed = 'personnel_feed';
    case PersonnelUpkeep = 'personnel_upkeep';
    case WorkCalendar = 'work_calendar';
    case OrgUnits = 'org_units';
    case Sla = 'sla';
    case Approvals = 'approvals';
    case Login = 'login';
    case Queue = 'queue';
    case Mail = 'mail';
    case Files = 'files';
    case Backup = 'backup';
    case Cleanup = 'cleanup';
    case Disk = 'disk';

    public function label(): string
    {
        return __("ui.system_check_{$this->value}");
    }

    public function schedule(): string
    {
        return __("ui.system_check_{$this->value}_schedule", ['time' => config('backup.time')]);
    }

    public function problem(): string
    {
        return __("ui.system_check_{$this->value}_problem");
    }

    public function impact(): string
    {
        return __("ui.system_check_{$this->value}_impact");
    }

    /**
     * Its heading on the Sistem Durumu page (ui.system_group_*).
     */
    public function group(): string
    {
        return match ($this) {
            self::Login, self::Mail, self::Queue, self::Sla, self::Approvals => 'requests',
            self::PersonnelFeed, self::PersonnelUpkeep, self::WorkCalendar, self::OrgUnits => 'people',
            self::Files, self::Backup, self::Cleanup, self::Disk => 'server',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::PersonnelFeed => 'heroicon-o-users',
            self::PersonnelUpkeep => 'heroicon-o-user-minus',
            self::WorkCalendar => 'heroicon-o-calendar-days',
            self::OrgUnits => 'heroicon-o-building-office-2',
            self::Sla => 'heroicon-o-clock',
            self::Approvals => 'heroicon-o-check-badge',
            self::Login => 'heroicon-o-key',
            self::Queue => 'heroicon-o-bell-alert',
            self::Mail => 'heroicon-o-envelope',
            self::Files => 'heroicon-o-paper-clip',
            self::Backup => 'heroicon-o-circle-stack',
            self::Cleanup => 'heroicon-o-archive-box',
            self::Disk => 'heroicon-o-server',
        };
    }

    /**
     * Without a single success for this long it counts as stopped; one
     * failed run is no reason to alarm anybody.
     */
    public function allowedMinutes(): int
    {
        return match ($this) {
            self::OrgUnits => 150,
            self::Approvals => 45,
            self::Backup, self::Cleanup => 26 * 60,
            self::Queue => 10,
            default => 20,
        };
    }

    /**
     * Nobody tries a nightly job again the same day: its first failure counts.
     */
    public function runsNightly(): bool
    {
        return in_array($this, [self::Backup, self::Cleanup], true);
    }

    /**
     * Only what this site is set up to do is watched.
     */
    public function applies(): bool
    {
        $readsHr = config('hr.source') === 'kafka' && ! config('hr.kafka.paused');

        return match ($this) {
            self::PersonnelFeed => $readsHr,
            self::PersonnelUpkeep => config('hr.source') === 'kafka',
            self::WorkCalendar => $readsHr && filled(config('hr.kafka.work_calendar_topic')),
            self::OrgUnits => $readsHr && filled(config('hr.kafka.events_topic')),
            self::Queue => config('queue.connections.'.config('queue.default').'.driver') === 'database',
            self::Login => (bool) config('services.keycloak.enabled'),
            self::Mail => config('mail.default') === 'smtp',
            self::Files => filled(config('filesystems.disks.s3.bucket')),
            self::Backup => (bool) config('backup.enabled'),
            default => true,
        };
    }
}

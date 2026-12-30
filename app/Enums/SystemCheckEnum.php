<?php

namespace App\Enums;

/**
 * What must keep working for the site to do its job, watched by
 * App\Services\SystemHealth. Texts: ui.system_check_{value}[_problem|_impact|_schedule].
 */
enum SystemCheckEnum: string
{
    case PersonnelFeed = 'personnel_feed';
    case HrChanges = 'hr_changes';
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
    case Peer = 'peer';
    case Disk = 'disk';

    /**
     * Its name in mails and on the console; the other site with its address.
     */
    public function label(): string
    {
        return $this->site() === null ? $this->title() : "{$this->title()} ({$this->site()})";
    }

    /**
     * Its name on the Sistem Durumu page, where the address has its own line.
     */
    public function title(): string
    {
        return __("ui.system_check_{$this->value}");
    }

    public function schedule(): string
    {
        return __("ui.system_check_{$this->value}_schedule", ['time' => config('backup.time')]);
    }

    public function problem(): string
    {
        return __("ui.system_check_{$this->value}_problem", ['site' => $this->site()]);
    }

    public function impact(): string
    {
        return __("ui.system_check_{$this->value}_impact", ['site' => $this->site()]);
    }

    public function advice(): string
    {
        return __("ui.system_check_{$this->value}_advice", ['site' => $this->site()]);
    }

    /**
     * Address of the other site of ours, which this one watches.
     */
    public function site(): ?string
    {
        return $this === self::Peer ? (string) parse_url((string) config('services.peer.url'), PHP_URL_HOST) : null;
    }

    /**
     * Its heading on the Sistem Durumu page (ui.system_group_*).
     */
    public function group(): string
    {
        return match ($this) {
            self::Login, self::Mail, self::Queue, self::Sla, self::Approvals => 'requests',
            self::PersonnelFeed, self::HrChanges, self::PersonnelUpkeep, self::WorkCalendar, self::OrgUnits => 'people',
            self::Files, self::Backup, self::Cleanup, self::Peer, self::Disk => 'server',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::PersonnelFeed => 'heroicon-o-users',
            self::HrChanges => 'heroicon-o-inbox-arrow-down',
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
            self::Peer => 'heroicon-o-globe-alt',
            self::Disk => 'heroicon-o-server',
        };
    }

    /**
     * Without a word from it for this long it counts as stopped.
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
     * This many failures in a row are a problem; fewer are a short hiccup.
     * A failed service is tried again every minute (SystemHealth::probe), so
     * these are minutes for them. A nightly job is not tried again the same
     * day: its first failure counts. The other site may be away for a deploy.
     */
    public function allowedFailures(): int
    {
        return match ($this) {
            self::Backup, self::Cleanup => 1,
            self::PersonnelFeed, self::Login, self::Mail, self::Files => 4,
            self::Peer => 10,
            default => 2,
        };
    }

    /**
     * Once a night, so its silence is measured in days.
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
            self::PersonnelFeed, self::HrChanges => $readsHr,
            self::PersonnelUpkeep => config('hr.source') === 'kafka',
            self::WorkCalendar => $readsHr && filled(config('hr.kafka.work_calendar_topic')),
            self::OrgUnits => $readsHr && filled(config('hr.kafka.events_topic')),
            self::Queue => config('queue.connections.'.config('queue.default').'.driver') === 'database',
            self::Login => (bool) config('services.keycloak.enabled'),
            self::Mail => config('mail.default') === 'smtp',
            self::Files => filled(config('filesystems.disks.s3.bucket')),
            self::Backup => (bool) config('backup.enabled'),
            self::Peer => filled(config('services.peer.url')),
            default => true,
        };
    }
}

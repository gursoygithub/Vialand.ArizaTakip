<?php

namespace App\Services;

use App\Console\Commands\KafkaCheckCommand;
use App\Enums\SystemCheckEnum;
use App\Models\Holiday;
use App\Support\DiskSpace;
use App\Support\HrKafka;
use App\Support\SystemAlerts;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

/**
 * Watches the site's own background work and the services it leans on
 * (SystemCheckEnum). Jobs report their result here (watch, succeeded,
 * failed); system:check tries the services and tells the holders of
 * SystemAlerts::PERMISSION what stopped, once a day while it lasts, and what
 * works again. A side job: its own trouble never stops what it watches.
 *
 * @phpstan-type Status array{check: SystemCheckEnum, broken: bool, level: string, state: string, percent: ?int, last_success_at: ?Carbon, reason: ?string, advice: ?string}
 */
class SystemHealth
{
    public const BROKEN = 'broken';

    public const REMINDER = 'reminder';

    public const FIXED = 'fixed';

    public const REMIND_AFTER_HOURS = 24;

    public const LEVEL_OK = 'ok';

    /** Has not run yet: neither good nor bad. */
    public const LEVEL_WAITING = 'waiting';

    /** The last try failed, but not for long enough to alarm anybody. */
    public const LEVEL_RETRY = 'retry';

    public const LEVEL_BAD = 'bad';

    /** This many notices given up within an hour are not a coincidence. */
    public const FAILED_JOBS_LIMIT = 5;

    /** The personnel consumer says it is alive once a minute. */
    private const CONSUMER = 'personnel_consumer';

    private const CONSUMER_SILENT_MINUTES = 10;

    /** A service that answers is tried this often, one that does not every minute. */
    private const TRY_EVERY_MINUTES = 5;

    /** HR sends something nearly every working day; this many without a word is not a coincidence. */
    public const HR_QUIET_WORKING_DAYS = 3;

    /** Without our own check for this long we could not tell anybody anything. */
    private const CHECK_SILENT_MINUTES = 5;

    /** What /health says when the site works but cannot report its problems. */
    public const ANSWER_SILENT = 'silent';

    /** When system:check last looked, and since when without a break (created_at). */
    private const CHECKED = 'system_check';

    private const RAN_KEY = 'system-check-ran';

    private static int $lastBeat = 0;

    /**
     * Runs a job and keeps how it ended; its exception goes on as before.
     *
     * @template T
     *
     * @param  Closure(): T  $job
     * @return T
     */
    public static function watch(SystemCheckEnum $check, Closure $job): mixed
    {
        try {
            $result = $job();
        } catch (Throwable $exception) {
            self::failed($check, $exception);

            throw $exception;
        }

        self::succeeded($check);

        return $result;
    }

    public static function succeeded(SystemCheckEnum $check): void
    {
        rescue(fn () => self::write($check->value, ['last_success_at' => now(), 'last_error' => null, 'failures' => 0]), report: false);
    }

    public static function failed(SystemCheckEnum $check, Throwable|string $error): void
    {
        $reason = is_string($error) ? $error : self::describe($error);
        Log::warning('Sistem kontrolü: iş başarısız.', ['is' => $check->value, 'sebep' => $reason]);

        rescue(fn () => DB::table('system_checks')->upsert(
            [['name' => $check->value, 'created_at' => now(), 'last_failure_at' => now(), 'last_error' => Str::limit($reason, 480), 'failures' => 1]],
            ['name'],
            ['last_failure_at', 'last_error', 'failures' => DB::raw('system_checks.failures + 1')],
        ), report: false);
    }

    /**
     * Called by the personnel consumer on every round, messages or not.
     */
    public static function consumerAlive(): void
    {
        if (time() - self::$lastBeat < 60) {
            return;
        }

        self::$lastBeat = time();
        rescue(fn () => self::write(self::CONSUMER, ['last_success_at' => now()]), report: false);
    }

    /**
     * Tries the services nobody else reports on. Only from the scheduler:
     * each try may wait some seconds for an answer. A service that failed is
     * tried again every minute, so a real outage is told within minutes and
     * a short hiccup is not told at all.
     */
    public static function probe(bool $onlyDue = false): void
    {
        self::noteCheck();
        $rows = DB::table('system_checks')->get()->keyBy('name');
        // A little early, or a minute is lost to the seconds a try takes.
        $recent = now()->subMinutes(self::TRY_EVERY_MINUTES)->addSeconds(30);

        $probes = [
            [SystemCheckEnum::PersonnelFeed, fn () => self::tryPersonnelFeed()],
            [SystemCheckEnum::Login, fn () => self::tryLogin()],
            [SystemCheckEnum::Mail, fn () => self::tryMail()],
            [SystemCheckEnum::Files, fn () => self::tryFiles()],
            [SystemCheckEnum::Peer, fn () => self::tryPeer()],
        ];

        foreach ($probes as [$check, $try]) {
            $row = $rows->get($check->value);
            $isFresh = $row?->last_success_at !== null && (int) $row->failures === 0 && Carbon::parse($row->last_success_at)->gt($recent);

            if ($check->applies() && ! ($onlyDue && $isFresh)) {
                rescue(fn () => self::watch($check, $try), report: false);
            }
        }
    }

    /**
     * After a break (deploy, server off) nothing could have run: the
     * silence of the jobs counts from here.
     */
    private static function noteCheck(): void
    {
        $last = DB::table('system_checks')->where('name', self::CHECKED)->value('last_success_at');
        $hadBreak = $last === null || Carbon::parse($last)->lt(now()->subMinutes(self::CHECK_SILENT_MINUTES));

        self::write(self::CHECKED, ['last_success_at' => now(), ...($hadBreak ? ['created_at' => now()] : [])]);
    }

    /**
     * Whether a problem here would reach anybody: the check runs and mail
     * goes out. If not, only somebody outside can tell (/health).
     */
    public static function canReport(): bool
    {
        $rows = DB::table('system_checks')->whereIn('name', [self::CHECKED, SystemCheckEnum::Mail->value])->get()->keyBy('name');
        $checked = $rows->get(self::CHECKED)?->last_success_at;
        $mail = $rows->get(SystemCheckEnum::Mail->value);

        return $checked !== null
            && Carbon::parse($checked)->gte(now()->subMinutes(self::CHECK_SILENT_MINUTES))
            && ! (SystemCheckEnum::Mail->applies() && $mail !== null && self::jobStatus(SystemCheckEnum::Mail, $mail)['broken']);
    }

    /**
     * @return Collection<int, Status>
     */
    public static function statuses(): Collection
    {
        $checks = array_values(array_filter(SystemCheckEnum::cases(), fn (SystemCheckEnum $check): bool => $check->applies()));

        // The clock of a check that has never run starts now.
        DB::table('system_checks')->insertOrIgnore(array_map(
            fn (SystemCheckEnum $check): array => ['name' => $check->value, 'created_at' => now()],
            $checks,
        ));
        $rows = DB::table('system_checks')->get()->keyBy('name');
        $since = $rows->get(self::CHECKED)?->created_at;

        return collect($checks)->map(fn (SystemCheckEnum $check): array => match ($check) {
            SystemCheckEnum::Queue => self::queueStatus(),
            SystemCheckEnum::Disk => self::diskStatus(DiskSpace::usage()),
            SystemCheckEnum::HrChanges => self::hrChangesStatus($rows->get($check->value)),
            default => self::jobStatus($check, $rows->get($check->value), $since ? Carbon::parse($since) : null),
        });
    }

    /**
     * All of it in one line: the worst that is there, and when we looked.
     *
     * @param  Collection<int, Status>  $statuses
     * @return array{level: string, title: string, checked_at: ?Carbon}
     */
    public static function summary(Collection $statuses): array
    {
        $count = fn (string $level): int => $statuses->where('level', $level)->count();
        $checked = rescue(fn () => DB::table('system_checks')->where('name', self::CHECKED)->value('last_success_at'), report: false);

        [$level, $title] = match (true) {
            $statuses->isEmpty() => [self::LEVEL_BAD, __('ui.system_status_unknown')],
            $count(self::LEVEL_BAD) > 0 => [self::LEVEL_BAD, __('ui.system_status_broken', ['count' => $count(self::LEVEL_BAD)])],
            $checked !== null && Carbon::parse($checked)->lt(now()->subMinutes(self::CHECK_SILENT_MINUTES)) => [self::LEVEL_RETRY, __('ui.system_status_stale')],
            $count(self::LEVEL_RETRY) > 0 => [self::LEVEL_RETRY, __('ui.system_status_retrying', ['count' => $count(self::LEVEL_RETRY)])],
            $count(self::LEVEL_WAITING) > 0 => [self::LEVEL_OK, __('ui.system_status_ok_waiting', ['count' => $count(self::LEVEL_WAITING)])],
            default => [self::LEVEL_OK, __('ui.system_status_ok')],
        };

        return ['level' => $level, 'title' => $title, 'checked_at' => $checked ? Carbon::parse($checked) : null];
    }

    /**
     * Tells what stopped, what is still down after a day and what works
     * again. Bell and mail are kept apart, so a mail that could not go is
     * tried again without ringing the bell twice.
     */
    public static function run(): void
    {
        rescue(fn () => Cache::put(self::RAN_KEY, true, now()->addMinutes(self::CHECK_SILENT_MINUTES)), report: false);

        Cache::lock('system-check', 240)->get(function (): void {
            $statuses = self::statuses();

            self::tell('alerted_at', $statuses, fn (string $kind, Collection $group): bool => SystemAlerts::bell(
                self::subject($kind, $group),
                $group->map(fn (array $status): string => $kind === self::FIXED ? $status['check']->label() : trim($status['reason'].' '.$status['advice']))->implode("\n"),
                $kind !== self::FIXED,
            ));

            if ($statuses->contains(fn (array $status): bool => $status['check'] === SystemCheckEnum::Mail && $status['broken'])) {
                // Mail is what is broken: its recovery is told by mail.
                DB::table('system_checks')->where('name', SystemCheckEnum::Mail->value)->whereNull('mailed_at')->update(['mailed_at' => now()]);

                return;
            }

            self::tell('mailed_at', $statuses, fn (string $kind, Collection $group): bool => SystemAlerts::mail(
                self::subject($kind, $group),
                'mail.system-health',
                ['kind' => $kind, 'heading' => self::subject($kind, $group), 'statuses' => $group->all()],
            ));
        });
    }

    /**
     * The scheduler asks for the check; when it is the scheduler that
     * stopped, the first person using the panel does (after their page).
     */
    public static function runIfSchedulerStopped(): void
    {
        rescue(function (): void {
            if (Cache::add(self::RAN_KEY, true, now()->addMinutes(self::CHECK_SILENT_MINUTES))) {
                app()->terminating(fn () => rescue(fn () => self::run()));
            }
        }, report: false);
    }

    /**
     * @param  Collection<int, Status>  $group
     */
    public static function subject(string $kind, Collection $group): string
    {
        $text = match (true) {
            $group->count() > 1 => __('ui.system_mail_many', ['count' => $group->count(), 'names' => $group->map(fn (array $status): string => $status['check']->label())->implode(', ')]),
            $kind === self::FIXED => $group->first()['check']->label(),
            default => $group->first()['check']->problem(),
        };

        return __("ui.system_mail_subject_{$kind}", ['text' => $text]);
    }

    /**
     * @param  'alerted_at'|'mailed_at'  $column
     * @param  Collection<int, Status>  $statuses
     * @param  Closure(string, Collection<int, Status>): bool  $send
     */
    private static function tell(string $column, Collection $statuses, Closure $send): void
    {
        $told = DB::table('system_checks')->pluck($column, 'name');
        $remindBefore = now()->subHours(self::REMIND_AFTER_HOURS);

        $groups = $statuses->groupBy(function (array $status) use ($told, $remindBefore): string {
            $at = $told->get($status['check']->value);

            return match (true) {
                $status['broken'] && $at === null => self::BROKEN,
                $status['broken'] && Carbon::parse($at)->lte($remindBefore) => self::REMINDER,
                ! $status['broken'] && $at !== null => self::FIXED,
                default => '',
            };
        })->forget('');

        foreach ($groups as $kind => $group) {
            if ($send($kind, $group->values())) {
                DB::table('system_checks')
                    ->whereIn('name', $group->map(fn (array $status): string => $status['check']->value))
                    ->update([$column => $kind === self::FIXED ? null : now()]);
            }
        }
    }

    /**
     * @param  ?Carbon  $watchedSince  since when we look without a break
     * @return Status
     */
    private static function jobStatus(SystemCheckEnum $check, object $row, ?Carbon $watchedSince = null): array
    {
        $success = $row->last_success_at ? Carbon::parse($row->last_success_at) : null;
        $failure = $row->last_failure_at ? Carbon::parse($row->last_failure_at) : null;
        $deadline = now()->subMinutes($check->allowedMinutes());
        $lastRunFailed = $failure !== null && $row->failures > 0;

        $heardOf = $success ?? Carbon::parse($row->created_at);
        // Nightly jobs are measured in days: a deploy must not hide a missed one.
        $isSilent = $heardOf->lt($deadline) && ($check->runsNightly() || $watchedSince === null || $watchedSince->lt($deadline));
        $broken = $isSilent || $row->failures >= $check->allowedFailures();
        $isTrying = $lastRunFailed && $failure->gte($deadline);

        return self::status(
            $check,
            $broken,
            ($success && ($broken || $lastRunFailed) ? __('ui.system_status_last', ['time' => $success->diffForHumans()]) : $success?->diffForHumans()) ?? __($broken ? 'ui.system_status_never' : 'ui.system_status_waiting'),
            $isTrying ? (string) $row->last_error : __('ui.system_reason_not_running'),
            $isTrying ? $check->advice() : __('ui.system_advice_scheduler'),
            $success,
            match (true) {
                $broken => self::LEVEL_BAD,
                $lastRunFailed => self::LEVEL_RETRY,
                $success === null => self::LEVEL_WAITING,
                default => self::LEVEL_OK,
            },
        );
    }

    /**
     * @return Status
     */
    private static function queueStatus(): array
    {
        $check = SystemCheckEnum::Queue;
        $connection = config('queue.connections.'.config('queue.default'));
        $late = now()->subMinutes($check->allowedMinutes())->getTimestamp();

        // Free jobs that are due, and those a worker took and never finished.
        $due = DB::connection($connection['connection'] ?? null)->table($connection['table'])
            ->where('available_at', '<=', now()->getTimestamp())
            ->where(fn ($query) => $query->whereNull('reserved_at')->orWhere('reserved_at', '<=', $late))
            ->selectRaw('count(*) as waiting, min(available_at) as oldest')
            ->first();
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count();
        $stuck = $due->waiting > 0 && (int) $due->oldest <= $late;

        return self::status(
            $check,
            $stuck || $failed >= self::FAILED_JOBS_LIMIT,
            $due->waiting > 0 ? __('ui.system_status_queue', ['count' => $due->waiting]) : __('ui.system_status_queue_empty'),
            $stuck
                ? __('ui.system_reason_queue', ['count' => $due->waiting, 'minutes' => intdiv(now()->getTimestamp() - (int) $due->oldest, 60)])
                : __('ui.system_reason_queue_failed', ['count' => $failed]),
            $stuck ? $check->advice() : __('ui.system_advice_queue_failed'),
        );
    }

    /**
     * Whether HR's changes really reach us. The connection may be fine and
     * the consumer running while nobody publishes anything: then leavers
     * stay at work here. Personnel and shift messages are looked at apart,
     * and the one silent for longer is shown.
     *
     * @return Status
     */
    private static function hrChangesStatus(object $row): array
    {
        $check = SystemCheckEnum::HrChanges;
        $latest = DB::table('hr_inbox_messages')
            ->selectRaw('max(case when occurred_at is not null then processed_at end) as personnel')
            ->selectRaw('max(case when occurred_at is null then processed_at end) as calendar')
            ->first();

        $feeds = collect(['personnel' => $latest->personnel] + (SystemCheckEnum::WorkCalendar->applies() ? ['calendar' => $latest->calendar] : []))
            ->map(fn (?string $at): array => ['last' => $at ? Carbon::parse($at) : null, 'since' => Carbon::parse($at ?? $row->created_at)])
            ->sortBy('since');
        $silent = $feeds->filter(fn (array $feed): bool => self::workingDaysSince($feed['since']) >= self::HR_QUIET_WORKING_DAYS);
        $oldest = $feeds->first();
        $broken = $silent->isNotEmpty();

        return self::status(
            $check,
            $broken,
            match (true) {
                $oldest['last'] === null => __($broken ? 'ui.system_status_hr_never' : 'ui.system_status_hr_waiting'),
                $broken => __('ui.system_status_last', ['time' => $oldest['last']->diffForHumans()]),
                default => $oldest['last']->diffForHumans(),
            },
            $silent->map(fn (array $feed, string $name): string => __("ui.system_reason_hr_{$name}", ['date' => $feed['since']->format('d.m.Y H:i')]))->implode(' '),
            $check->advice(),
            $oldest['last'],
            match (true) {
                $broken => self::LEVEL_BAD,
                $oldest['last'] === null => self::LEVEL_WAITING,
                default => self::LEVEL_OK,
            },
        );
    }

    /**
     * Whole working days between that day and today, both left out.
     */
    private static function workingDaysSince(Carbon $since): int
    {
        $holidays = Holiday::query()
            ->whereBetween('date', [$since->toDateString(), now()->toDateString()])
            ->get()
            ->map(fn (Holiday $holiday): string => $holiday->date->toDateString());
        $count = 0;

        for ($day = $since->copy()->startOfDay()->addDay(); $day->lt(today()) && $count < self::HR_QUIET_WORKING_DAYS; $day->addDay()) {
            $count += $day->isWeekday() && ! $holidays->contains($day->toDateString()) ? 1 : 0;
        }

        return $count;
    }

    /**
     * @param  array{percent: int, free_gb: float, total_gb: float}  $usage
     * @return Status
     */
    public static function diskStatus(array $usage): array
    {
        return self::status(
            SystemCheckEnum::Disk,
            $usage['percent'] >= DiskSpace::ALERT_PERCENT,
            __('ui.system_status_disk', ['percent' => $usage['percent'], 'free' => $usage['free_gb']]),
            __('ui.system_reason_disk', ['percent' => $usage['percent'], 'free' => $usage['free_gb'], 'total' => $usage['total_gb']]),
            SystemCheckEnum::Disk->advice(),
            percent: $usage['percent'],
        );
    }

    /**
     * @return Status
     */
    private static function status(SystemCheckEnum $check, bool $broken, string $state, string $reason, string $advice, ?Carbon $success = null, ?string $level = null, ?int $percent = null): array
    {
        return [
            'check' => $check,
            'broken' => $broken,
            'level' => $level ?? ($broken ? self::LEVEL_BAD : self::LEVEL_OK),
            'percent' => $percent,
            'state' => $state,
            'last_success_at' => $success,
            'reason' => $broken || $level === self::LEVEL_RETRY ? $reason : null,
            'advice' => $broken ? $advice : null,
        ];
    }

    /**
     * The consumer is running and HR's broker answers: a running consumer
     * waits quietly when the broker is gone.
     */
    private static function tryPersonnelFeed(): void
    {
        $beat = DB::table('system_checks')->where('name', self::CONSUMER)->value('last_success_at');

        if ($beat === null || Carbon::parse($beat)->lt(now()->subMinutes(self::CONSUMER_SILENT_MINUTES))) {
            throw new RuntimeException(__('ui.system_reason_consumer'));
        }

        try {
            HrKafka::partitions((string) config('hr.kafka.topic'));
        } catch (Throwable $exception) {
            throw new RuntimeException(KafkaCheckCommand::explain(HrKafka::reason($exception->getMessage())));
        }
    }

    /**
     * The corporate sign-in page's own server answers for our realm.
     */
    private static function tryLogin(): void
    {
        $issuer = rtrim((string) config('services.keycloak.base_url'), '/').'/realms/'.config('services.keycloak.realms');
        $answer = rescue(fn () => Http::connectTimeout(5)->timeout(10)->acceptJson()->get($issuer.'/.well-known/openid-configuration')->json('issuer'), report: false);

        if ($answer !== $issuer) {
            throw new RuntimeException(__('ui.system_reason_login'));
        }
    }

    /**
     * Connects and signs in to the mail server; nothing is sent.
     */
    private static function tryMail(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();

        if (! $transport instanceof SmtpTransport) {
            return;
        }

        if (($stream = $transport->getStream()) instanceof SocketStream) {
            $stream->setTimeout(10);
        }

        try {
            $transport->start();
        } catch (Throwable $exception) {
            // Its text may name the account: only the kind goes out.
            throw new RuntimeException(__(Str::contains($exception->getMessage(), 'authenticat', true) ? 'ui.system_reason_mail_login' : 'ui.system_reason_mail'));
        } finally {
            rescue(fn () => $transport->stop(), report: false);
        }
    }

    /**
     * Writes one small file (always the same, one per site) and reads it back.
     */
    private static function tryFiles(): void
    {
        $content = (string) Str::uuid();
        $path = 'health-checks/live-'.Str::slug((string) config('app.url')).'.txt';
        $read = rescue(function () use ($path, $content): ?string {
            $disk = Storage::build([...config('filesystems.disks.s3'), 'throw' => true, 'retries' => 1, 'http' => ['connect_timeout' => 5, 'timeout' => 15]]);
            $disk->put($path, $content);

            return $disk->get($path);
        }, report: false);

        if ($read !== $content) {
            throw new RuntimeException(__('ui.system_reason_files'));
        }
    }

    /**
     * Our other site answers and could report its own problems.
     */
    private static function tryPeer(): void
    {
        $url = rtrim((string) config('services.peer.url'), '/').'/health';
        $answer = rescue(fn () => Http::connectTimeout(5)->timeout(10)->get($url), report: false);

        if ($answer?->status() !== 200 || trim($answer->body()) !== 'ok') {
            throw new RuntimeException(match (true) {
                $answer === null => __('ui.system_reason_peer'),
                trim($answer->body()) === self::ANSWER_SILENT => __('ui.system_reason_peer_silent'),
                default => __('ui.system_reason_peer_status', ['code' => $answer->status()]),
            });
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function write(string $name, array $values): void
    {
        DB::table('system_checks')->upsert([['name' => $name, 'created_at' => now(), ...$values]], ['name'], array_keys($values));
    }

    /**
     * A database error's text may carry personal data; only its code goes out.
     */
    private static function describe(Throwable $error): string
    {
        return $error instanceof QueryException
            ? __('ui.system_reason_database', ['code' => $error->getCode()])
            : Str::limit($error->getMessage(), 300);
    }
}

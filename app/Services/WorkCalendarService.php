<?php

namespace App\Services;

use App\Enums\TaskStatusEnum;
use App\Models\Employee;
use App\Models\Ticket;
use App\Models\WorkCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * A person's own working time from GYS.HR's work calendar (stored by
 * WorkCalendarEventHandler). Only WORK intervals count; breaks, leave and
 * hours off do not. Days HR sent no plan for fall back to the team's
 * calendar, as the HR guide asks.
 */
class WorkCalendarService
{
    public const WORKING = 'working';

    public const OFF = 'off';

    public const LEAVE = 'leave';

    /**
     * @var array<string, object|null>
     */
    private array $states = [];

    /**
     * Working minutes of the person between the two instants: their WORK
     * time on days with a plan, the fallback calendar's time on days
     * without. Null when HR has sent no plan for any of these days, so the
     * caller keeps its own rule.
     */
    public function workMinutes(Employee $employee, CarbonInterface $from, CarbonInterface $to, ?WorkCalendar $fallback): ?int
    {
        if ($to->lessThanOrEqualTo($from) || ($state = $this->state($employee)) === null) {
            return $to->lessThanOrEqualTo($from) ? 0 : null;
        }

        $zone = $state->time_zone;
        $key = $this->key($employee);
        $firstDay = CarbonImmutable::instance($from)->setTimezone($zone)->startOfDay();
        $lastDay = CarbonImmutable::instance($to)->setTimezone($zone)->startOfDay();

        $covered = DB::table('work_calendar_days')->where($key)
            ->whereBetween('date', [$firstDay->toDateString(), $lastDay->toDateString()])
            ->pluck('date')
            ->map(fn ($date): string => substr((string) $date, 0, 10))
            ->flip();

        if ($covered->isEmpty()) {
            return null;
        }

        $all = $this->intervals($key, $from, $to, null);
        $seconds = $this->overlap($all->where('type', 'WORK'), $from, $to);

        // Days without a plan: the fallback calendar, minus whatever a
        // planned night shift of the day before covers of them (work, break
        // or leave alike).
        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            if ($covered->has($day->toDateString())) {
                continue;
            }

            $start = CarbonImmutable::instance($from)->max($day->utc());
            $end = CarbonImmutable::instance($to)->min($day->addDay()->utc());

            if ($end->greaterThan($start)) {
                $calendar = app(WorkingTimeCalculator::class)->workingMinutesBetween($start, $end, $fallback) * 60;
                $seconds += max(0, $calendar - $this->overlap($all, $start, $end));
            }
        }

        return intdiv((int) $seconds, 60);
    }

    /**
     * Whether HR has sent a work calendar for the person at all.
     */
    public function hasPlan(Employee $employee): bool
    {
        return $this->state($employee) !== null;
    }

    /**
     * working, off or leave right now; null when HR has no plan for today.
     */
    public function statusAt(Employee $employee, ?CarbonInterface $at = null): ?string
    {
        if (($state = $this->state($employee)) === null) {
            return null;
        }

        $at = CarbonImmutable::instance($at ?? now());
        $key = $this->key($employee);
        $today = $at->setTimezone($state->time_zone)->toDateString();
        $day = DB::table('work_calendar_days')->where($key)->where('date', $today)->first();
        $now = $this->intervals($key, $at, $at->addSecond(), ['WORK', 'LEAVE']);

        return match (true) {
            $now->contains('type', 'LEAVE') => self::LEAVE,
            $now->contains('type', 'WORK') => self::WORKING,
            $day === null => null,
            (bool) $day->is_on_leave => self::LEAVE,
            default => self::OFF,
        };
    }

    /**
     * When the person's next working time begins, within a week: "bugün
     * 16:00", "yarın 08:30" or "18 Ara 08:30". Null without a plan or when
     * none is known.
     */
    public function nextShiftLabel(Employee $employee, ?CarbonInterface $after = null): ?string
    {
        if (($state = $this->state($employee)) === null) {
            return null;
        }

        $after = CarbonImmutable::instance($after ?? now());
        $next = DB::table('work_calendar_intervals')->where($this->key($employee))
            ->where('type', 'WORK')
            ->where('starts_at', '>', $after->utc()->format('Y-m-d H:i:s'))
            ->where('starts_at', '<', $after->addDays(7)->utc()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')
            ->value('starts_at');

        if ($next === null) {
            return null;
        }

        $local = CarbonImmutable::parse($next, 'UTC')->setTimezone($state->time_zone);
        $today = $after->setTimezone($state->time_zone)->startOfDay();

        return match (true) {
            $local->isSameDay($today) => __('ui.next_shift_today', ['time' => $local->format('H:i')]),
            $local->isSameDay($today->addDay()) => __('ui.next_shift_tomorrow', ['time' => $local->format('H:i')]),
            default => __('ui.next_shift_on', ['date' => $local->translatedFormat('d M'), 'time' => $local->format('H:i')]),
        };
    }

    /**
     * A whole day of approved leave today (not an hour or half a day).
     */
    public function onLeaveToday(Employee $employee): bool
    {
        if (($state = $this->state($employee)) === null) {
            return false;
        }

        return DB::table('work_calendar_days')->where($this->key($employee))
            ->where('date', now()->setTimezone($state->time_zone)->toDateString())
            ->where('is_on_leave', true)
            ->exists();
    }

    /**
     * "Bugün: 08:30–18:00 · Sabah", "Bugün: İzinde"; null when HR sent no
     * plan for today. Same wording as the plan on the person's page.
     */
    public function todayLabel(Employee $employee): ?string
    {
        $plan = $this->dayPlans($employee, null, 1)[0] ?? null;

        return $plan === null || ! $plan['known']
            ? null
            : __('ui.work_plan_today').': '.$plan['label'];
    }

    /**
     * The person's plan for $days days from $from as HR sent it: per day a
     * label ("08:30–17:00 · Sabah", "İzinde", "Resmi tatil", "Çalışmıyor"),
     * a colour and its intervals in local time. Null when HR has sent no
     * plan for the person at all; a day missing from the plan says so.
     *
     * @return array<int, array{date: CarbonImmutable, today: bool, known: bool, label: string, tone: string, intervals: string}>|null
     */
    public function dayPlans(Employee $employee, ?CarbonInterface $from = null, int $days = 7): ?array
    {
        if (($state = $this->state($employee)) === null) {
            return null;
        }

        $key = $this->key($employee);
        $today = CarbonImmutable::instance(now())->setTimezone($state->time_zone)->startOfDay();
        $first = CarbonImmutable::instance($from ?? now())->setTimezone($state->time_zone)->startOfDay();
        $last = $first->addDays($days - 1);
        $range = [$first->toDateString(), $last->toDateString()];

        $rows = DB::table('work_calendar_days')->where($key)->whereBetween('date', $range)->get()
            ->keyBy(fn (object $day): string => substr((string) $day->date, 0, 10));
        $intervals = DB::table('work_calendar_intervals')->where($key)->whereBetween('date', $range)->orderBy('starts_at')->get()
            ->groupBy(fn (object $interval): string => substr((string) $interval->date, 0, 10));

        $plans = [];

        for ($date = $first; $date->lessThanOrEqualTo($last); $date = $date->addDay()) {
            $day = $rows->get($date->toDateString());
            $own = $intervals->get($date->toDateString(), collect());
            [$label, $tone] = $this->describeDay($day, $own->contains('type', 'LEAVE'));

            $plans[] = [
                'date' => $date,
                'today' => $date->equalTo($today),
                'known' => $day !== null,
                'label' => $label,
                'tone' => $tone,
                'intervals' => $own->map(fn (object $interval): string => (Lang::has($name = 'ui.interval_'.Str::lower($interval->type)) ? __($name) : $interval->type)
                    .' '.$this->localSpan($interval, $state->time_zone))->implode(' · '),
            ];
        }

        return $plans;
    }

    /**
     * When HR's plan for the person last changed; null without a plan.
     */
    public function planUpdatedAt(Employee $employee): ?CarbonImmutable
    {
        $state = $this->state($employee);

        return $state?->updated_at !== null ? CarbonImmutable::parse($state->updated_at) : null;
    }

    /**
     * @return array{0: string, 1: string} label and colour of one day
     */
    private function describeDay(?object $day, bool $partialLeave): array
    {
        return match (true) {
            $day === null => [__('ui.shift_day_unknown'), 'gray'],
            (bool) $day->is_on_leave => [__('ui.shift_day_leave'), 'warning'],
            ! $day->is_working_day && $day->is_holiday => [__('ui.shift_day_holiday'), 'info'],
            ! $day->is_working_day || $day->shift_start === null => [__('ui.shift_day_off'), 'gray'],
            default => [
                trim($day->shift_start.'–'.$day->shift_end.(filled($day->shift_name) ? ' · '.$day->shift_name : ''))
                    .($partialLeave ? ' · '.__('ui.shift_day_partial_leave') : ''),
                $partialLeave ? 'warning' : 'success',
            ],
        };
    }

    private function localSpan(object $interval, string $zone): string
    {
        $start = CarbonImmutable::parse($interval->starts_at, 'UTC')->setTimezone($zone);
        $end = CarbonImmutable::parse($interval->ends_at, 'UTC')->setTimezone($zone);

        return $start->format('H:i').'–'.$end->format('H:i').($end->isSameDay($start) ? '' : ' (+1)');
    }

    /**
     * People on a whole day of leave today who still hold work: the supervisor (or who
     * manages the team for them) is told once a day per person and team,
     * to hand the work over. Their own clock already stands still.
     */
    public function reportLeaveWithWork(): int
    {
        $tickets = Ticket::query()
            ->whereNotNull('team_id')
            ->whereNotNull('employee_id')
            ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS])
            ->with(['employee.company', 'team'])
            ->get();
        $reported = 0;

        foreach ($tickets->groupBy(fn (Ticket $ticket): string => $ticket->employee_id.'|'.$ticket->team_id) as $group) {
            $first = $group->first();

            if (! $this->onLeaveToday($first->employee)
                || ! Cache::add('leave-with-work:'.$first->employee_id.':'.$first->team_id.':'.today()->toDateString(), true, now()->addDay())) {
                continue;
            }

            $recipients = app(DelegationService::class)->supervisorRecipients($first->team);

            if ($recipients->isEmpty()) {
                continue;
            }

            Notification::make()
                ->warning()
                ->title(__('ui.leave_with_work_title', ['name' => $first->employee->name, 'count' => $group->count()]))
                ->body(__('ui.leave_with_work_body', ['team' => $first->team->name, 'tickets' => $group->pluck('ticket_no')->implode(', ')]))
                ->sendToDatabase($recipients);
            $reported++;
        }

        return $reported;
    }

    /**
     * @return array{personnel_id: string, company_external_id: string}|null
     */
    public function key(Employee $employee): ?array
    {
        $personnelId = Str::lower((string) $employee->personnel_id);
        $companyId = Str::lower((string) $employee->company?->external_id);

        return Str::isUuid($personnelId) && Str::isUuid($companyId)
            ? ['personnel_id' => $personnelId, 'company_external_id' => $companyId]
            : null;
    }

    private function state(Employee $employee): ?object
    {
        $key = $this->key($employee);

        if ($key === null) {
            return null;
        }

        $id = implode('|', $key);

        return array_key_exists($id, $this->states)
            ? $this->states[$id]
            : $this->states[$id] = DB::table('work_calendar_states')->where($key)->first();
    }

    /**
     * @param  array<string, string>  $key
     * @param  array<int, string>|null  $types  every type when null
     * @return Collection<int, object>
     */
    private function intervals(array $key, CarbonInterface $from, CarbonInterface $to, ?array $types): Collection
    {
        return DB::table('work_calendar_intervals')->where($key)
            ->when($types !== null, fn ($query) => $query->whereIn('type', $types))
            ->where('starts_at', '<', CarbonImmutable::instance($to)->utc()->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', CarbonImmutable::instance($from)->utc()->format('Y-m-d H:i:s'))
            ->get(['starts_at', 'ends_at', 'type']);
    }

    /**
     * Seconds of the intervals inside [from, to].
     *
     * @param  Collection<int, object>  $intervals
     */
    private function overlap(Collection $intervals, CarbonInterface $from, CarbonInterface $to): int
    {
        $from = CarbonImmutable::instance($from)->utc();
        $to = CarbonImmutable::instance($to)->utc();

        return (int) $intervals->sum(function (object $interval) use ($from, $to): int {
            $start = CarbonImmutable::parse($interval->starts_at, 'UTC')->max($from);
            $end = CarbonImmutable::parse($interval->ends_at, 'UTC')->min($to);

            return $end->greaterThan($start) ? $end->getTimestamp() - $start->getTimestamp() : 0;
        });
    }
}

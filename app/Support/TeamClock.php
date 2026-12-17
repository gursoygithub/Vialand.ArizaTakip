<?php

namespace App\Support;

use App\Models\WorkCalendar;
use App\Services\WorkingTimeCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A team's working time from its people's HR plans: the team's clock runs
 * while at least one of them (supervisor included) works. A person counts
 * with the WORK intervals of their plan; on a day their plan does not
 * cover (or with no plan at all) with the team's own calendar, the same
 * fallback their personal time uses.
 */
class TeamClock
{
    /**
     * Days loaded per query.
     */
    private const CHUNK_DAYS = 14;

    /**
     * Merged working windows per local day.
     *
     * @var array<string, array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>>
     */
    private array $days = [];

    /**
     * @param  array<int, array{personnel_id: string, company_external_id: string}>  $keys  plan keys of the people HR plans
     * @param  int  $unplanned  people without any plan (they follow the fallback)
     */
    public function __construct(
        public readonly int $teamId,
        public readonly ?WorkCalendar $fallback,
        private readonly array $keys,
        private readonly int $unplanned,
    ) {}

    /**
     * Working windows of the day (app time zone), merged and in order.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function windowsOn(CarbonImmutable $day): array
    {
        $day = $day->startOfDay();

        if (! array_key_exists($day->toDateString(), $this->days)) {
            $this->load($day);
        }

        return $this->days[$day->toDateString()];
    }

    private function load(CarbonImmutable $first): void
    {
        $last = $first->addDays(self::CHUNK_DAYS - 1);
        $calculator = app(WorkingTimeCalculator::class);
        $fromUtc = $first->utc()->format('Y-m-d H:i:s');
        $toUtc = $last->addDay()->utc()->format('Y-m-d H:i:s');

        $covered = [];
        $intervals = collect();

        if ($this->keys !== []) {
            $where = function ($query): void {
                foreach ($this->keys as $key) {
                    $query->orWhere(fn ($q) => $q->where($key));
                }
            };

            DB::table('work_calendar_days')->where($where)
                ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
                ->get(['personnel_id', 'company_external_id', 'date'])
                ->each(function (object $row) use (&$covered): void {
                    $covered[substr((string) $row->date, 0, 10)][$row->personnel_id.'|'.$row->company_external_id] = true;
                });

            $intervals = DB::table('work_calendar_intervals')->where($where)
                ->where('type', 'WORK')
                ->where('starts_at', '<', $toUtc)
                ->where('ends_at', '>', $fromUtc)
                ->get(['starts_at', 'ends_at']);
        }

        for ($day = $first; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            $date = $day->toDateString();
            $start = $day;
            $end = $day->addDay();
            $windows = [];

            foreach ($intervals as $interval) {
                $open = CarbonImmutable::parse($interval->starts_at, 'UTC')->setTimezone($day->getTimezone())->max($start);
                $close = CarbonImmutable::parse($interval->ends_at, 'UTC')->setTimezone($day->getTimezone())->min($end);

                if ($close->greaterThan($open)) {
                    $windows[] = [$open, $close];
                }
            }

            // People with no plan for this day work on the team's calendar.
            if ($this->unplanned > 0 || count($covered[$date] ?? []) < count($this->keys)) {
                foreach ($calculator->calendarWindowsOn($this->fallback, $day) as $window) {
                    $windows[] = $window;
                }
            }

            $this->days[$date] = self::merge($windows);
        }
    }

    /**
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $windows
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private static function merge(array $windows): array
    {
        usort($windows, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($windows as [$open, $close]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $open->lessThanOrEqualTo($merged[$last][1])) {
                $merged[$last][1] = $merged[$last][1]->max($close);
            } else {
                $merged[] = [$open, $close];
            }
        }

        return $merged;
    }
}

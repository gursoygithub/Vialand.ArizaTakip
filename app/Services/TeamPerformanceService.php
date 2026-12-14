<?php

namespace App\Services;

use App\Enums\BreachAttributionEnum;
use App\Enums\SlaCycleOutcomeEnum;
use App\Enums\TaskStatusEnum;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAssignment;
use App\Models\TicketHold;
use App\Models\TicketSlaCycle;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Performance figures of the team model. Explained for managers in
 * docs/performans-hesaplama.html; keep both in step.
 *
 *  - The unit is the request: one that was reopened still counts once.
 *  - It counts once resolved, or as soon as it is late (also while still
 *    open, and when it is cancelled late). Rejected, transferred in time
 *    and exempted requests never count.
 *  - The team is late when the team's deadline passed. A person is late
 *    only when they held the request longer than the whole target
 *    (TicketWorkflowService::latePeople()).
 *  - The resolver is whoever held the request last. Reopens, refused
 *    resolutions and satisfaction are shown beside the score, never in it.
 *  - Ended cycles are picked by the moment they ended; open ones belong to
 *    any period that reaches up to now.
 */
class TeamPerformanceService
{
    /**
     * Statuses in which a request is still on its holder's plate.
     *
     * @var array<int, TaskStatusEnum>
     */
    public const ACTIVE_STATUSES = [
        TaskStatusEnum::OPEN,
        TaskStatusEnum::ASSIGNED,
        TaskStatusEnum::IN_PROGRESS,
        TaskStatusEnum::ON_HOLD,
    ];

    /**
     * Below this many requests a percentage says little: it is shown
     * without a good or bad colour.
     */
    public const ENOUGH_REQUESTS = 5;

    public function __construct(
        private WorkingTimeCalculator $calculator,
        private TicketWorkflowService $workflow,
    ) {}

    /**
     * success, warning, danger, or gray when there is too little to judge.
     */
    public static function tone(?float $value, ?float $target, int $total): string
    {
        return match (true) {
            $value === null || $target === null || $total < self::ENOUGH_REQUESTS => 'gray',
            $value >= $target => 'success',
            $value >= $target * 0.75 => 'warning',
            default => 'danger',
        };
    }

    /**
     * Teams the viewer may report on: all for super_admin / ticket.view.all,
     * otherwise the teams they supervise.
     *
     * @return Collection<int, Team>
     */
    public function teamsVisibleTo(User $viewer): Collection
    {
        $query = Team::query()->with('ticketType')->orderBy('name');

        if ($viewer->hasRole('super_admin') || $viewer->can('ticket.view.all')) {
            return $query->get();
        }

        $employeeIds = $viewer->employeeIds();

        // Their own teams, and those whose report was delegated to them.
        $delegated = app(DelegationService::class)->delegatedTeamIds($viewer, DelegationService::VIEW_REPORT);

        return $query->where(fn ($q) => $q->whereIn('supervisor_employee_id', $employeeIds === [] ? [0] : $employeeIds)->orWhereIn('id', $delegated))->get();
    }

    /**
     * @param  array{team_ids?: array<int, int>, ticket_type_id?: int|null}  $filters
     * @return array{summary: array<string, mixed>, teams: array<int, array<string, mixed>>, people: array<int, array<string, mixed>>, types: array<int, array<string, mixed>>, companies: array<int, array<string, mixed>>}
     */
    public function report(CarbonInterface $from, CarbonInterface $to, User $viewer, array $filters = []): array
    {
        $teamIds = $this->teamsVisibleTo($viewer)->pluck('id');

        if (! empty($filters['team_ids'])) {
            $teamIds = $teamIds->intersect($filters['team_ids']);
        }

        $rows = $this->rows(TicketSlaCycle::query()
            ->whereIn('team_id', $teamIds)
            ->when($filters['ticket_type_id'] ?? null, fn (Builder $q, $typeId) => $q->whereHas('team', fn (Builder $t) => $t->where('ticket_type_id', $typeId))), $from, $to);
        $counted = $rows->where('counts', true);

        return [
            'summary' => $this->aggregate($rows) + [
                'teams' => $counted->pluck('team_id')->unique()->count(),
            ],
            'teams' => $rows->groupBy('team_id')
                ->map(fn (Collection $group): array => [
                    'name' => $group->first()['team_name'],
                    'type' => $group->first()['type_name'],
                ] + $this->aggregate($group))
                ->sortBy('name')->values()->all(),
            'types' => $rows->groupBy('type_name')
                ->map(fn (Collection $group, string $type): array => ['name' => $type] + $this->aggregate($group))
                ->sortBy('name')->values()->all(),
            'people' => $this->people($rows),
            'companies' => $this->companies($rows),
        ];
    }

    /**
     * One person's figures across every team they worked in, by the same
     * rules as the report.
     *
     * @return array{summary: array<string, mixed>, last30: array<string, mixed>, teams: array<int, array<string, mixed>>, priorities: array<int, array<string, mixed>>, holds: array<string, mixed>, holds_last30: array<string, mixed>}
     */
    public function personReport(Employee $employee): array
    {
        // Every HR record of the person counts (see Employee::personIds()).
        $ids = $employee->personIds();

        $rows = $this->rows(TicketSlaCycle::query()
            ->whereHas('assignments', fn (Builder $a) => $a->whereIn('employee_id', $ids)))
            ->filter(fn (array $row): bool => $row['counts']
                && ($row['resolver']?->personKey() === $employee->personKey() || $this->isLate($row, $employee)))
            ->values();

        $since = now()->subDays(30);

        return [
            'summary' => $this->personFigures($rows, $employee),
            'last30' => $this->personFigures($rows->filter(fn (array $row): bool => $row['ended_at'] === null || $row['ended_at'] >= $since), $employee),
            'teams' => $rows->groupBy('team_id')
                ->map(fn (Collection $group): array => [
                    'name' => $group->first()['team_name'],
                    'type' => $group->first()['type_name'],
                ] + $this->personFigures($group, $employee))
                ->sortBy('name')->values()->all(),
            'priorities' => $rows->groupBy(fn (array $row): int => $row['priority']->value)
                ->sortKeysDesc()
                ->map(fn (Collection $group): array => [
                    'priority' => $group->first()['priority'],
                ] + $this->personFigures($group, $employee))
                ->values()->all(),
            'holds' => $this->holdFigures($employee),
            'holds_last30' => $this->holdFigures($employee, $since),
        ];
    }

    /**
     * Holds the person started: how often, how long in working minutes (an
     * open hold counts up to now), how many outlasted the team's alert
     * limit, and the split by reason.
     *
     * @return array{count: int, open: int, minutes: int, overdue: int, reasons: array<string, int>}
     */
    public function holdFigures(Employee $employee, ?CarbonInterface $since = null): array
    {
        $holds = TicketHold::query()
            ->whereIn('employee_id', $employee->personIds())
            ->when($since, fn (Builder $q) => $q->where('started_at', '>=', $since))
            ->with('team.workCalendar')
            ->get();

        $now = now();

        return [
            'count' => $holds->count(),
            'open' => $holds->whereNull('ended_at')->count(),
            'minutes' => (int) $holds->sum(fn (TicketHold $hold): int => $hold->working_minutes
                ?? $this->calculator->workingMinutesBetween($hold->started_at, $now, $hold->team?->workCalendar)),
            'overdue' => $holds->whereNotNull('alerted_at')->count(),
            'reasons' => $holds->groupBy(fn (TicketHold $hold): string => $hold->reason->getLabel())
                ->map->count()->sortDesc()->all(),
        ];
    }

    /**
     * Requests on the person's plate right now, and those they are late on
     * themselves.
     *
     * @return array{active: int, breached: int}
     */
    public function currentWorkload(Employee $employee): array
    {
        $query = Ticket::query()
            ->whereNotNull('team_id')
            ->whereIn('employee_id', $employee->personIds())
            ->whereIn('status', self::ACTIVE_STATUSES);

        return [
            'active' => (clone $query)->count(),
            'breached' => TicketSlaCycle::query()
                ->running()
                ->where('exempted', false)
                ->whereIn('ticket_id', (clone $query)->select('id'))
                ->with(['workCalendar', 'assignments.employee'])
                ->get()
                ->filter(fn (TicketSlaCycle $cycle): bool => $this->workflow->latePeople($cycle)
                    ->contains(fn (Employee $late): bool => $late->personKey() === $employee->personKey()))
                ->count(),
        ];
    }

    /**
     * The same figures for any set of requests (dashboard).
     *
     * @return array<string, mixed>
     */
    public function figuresFor(Builder $tickets, CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->aggregate($this->rows(TicketSlaCycle::query()->whereIn('ticket_id', $tickets->select('tickets.id')), $from, $to));
    }

    /**
     * Cycles of the period as flat records. Without a period: all.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(Builder $query, ?CarbonInterface $from = null, ?CarbonInterface $to = null): Collection
    {
        $open = fn (Builder $q): Builder => $q->whereNull('ended_at')->where(fn (Builder $w) => $w
            ->whereNotNull('resolved_at')
            ->orWhere('resolution_breached', true)
            ->orWhere('resolution_due_at', '<', now()));

        $cycles = $query
            ->where(function (Builder $q) use ($from, $to, $open): void {
                $q->where(fn (Builder $ended) => $ended->whereNotNull('ended_at')
                    ->when($from, fn (Builder $w) => $w->where('ended_at', '>=', $from))
                    ->when($to, fn (Builder $w) => $w->where('ended_at', '<=', $to)));

                if ($to === null || $to >= now()) {
                    $q->orWhere($open);
                }
            })
            ->with(['team.ticketType', 'workCalendar', 'assignments.employee.company'])
            ->get();

        $next = TicketSlaCycle::query()
            ->whereIn('ticket_id', $cycles->pluck('ticket_id')->unique())
            ->where('cycle_no', '>', 1)
            ->get(['ticket_id', 'cycle_no', 'team_id'])
            ->mapWithKeys(fn (TicketSlaCycle $cycle): array => ["{$cycle->ticket_id}:{$cycle->cycle_no}:{$cycle->team_id}" => true])
            ->all();

        return $cycles->map(fn (TicketSlaCycle $cycle): array => $this->describe($cycle, $next))->toBase();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isLate(array $row, Employee $employee): bool
    {
        return $row['late']->contains(fn (Employee $late): bool => $late->personKey() === $employee->personKey());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function requests(Collection $rows): int
    {
        return $rows->pluck('ticket_id')->unique()->count();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  counted rows the person resolved or was late on
     * @return array<string, mixed>
     */
    private function personFigures(Collection $rows, Employee $employee): array
    {
        $total = $this->requests($rows);
        $late = $this->requests($rows->filter(fn (array $row): bool => $this->isLate($row, $employee)));
        $resolved = $rows->filter(fn (array $row): bool => $row['resolver']?->personKey() === $employee->personKey());
        $scores = $resolved->pluck('satisfaction')->filter();
        $minutes = $resolved->pluck('resolver_minutes')->filter(fn ($m) => $m !== null);

        return [
            'total' => $total,
            'on_time' => $total - $late,
            'personal_breaches' => $late,
            'compliance' => $total > 0 ? round(($total - $late) / $total * 100, 1) : null,
            'target' => $total > 0 ? round($rows->avg('threshold'), 1) : null,
            'resolved' => $this->requests($resolved),
            'reopened' => $this->requests($resolved->where('reopened', true)),
            'rejections' => $resolved->sum('rejections'),
            'satisfaction' => $scores->isNotEmpty() ? round($scores->avg(), 2) : null,
            'rated' => $scores->count(),
            'avg_resolution_minutes' => $minutes->isNotEmpty() ? (int) round($minutes->avg()) : null,
        ];
    }

    /**
     * One flat record per cycle with everything the aggregations need.
     *
     * @param  array<string, true>  $next  existing cycles as "ticket:no:team"
     * @return array<string, mixed>
     */
    private function describe(TicketSlaCycle $cycle, array $next): array
    {
        $overdue = $cycle->resolution_breached
            || ($cycle->isOpen() && ! $cycle->isPaused() && $cycle->resolution_due_at->isPast());

        $counts = ! $cycle->exempted && match ($cycle->outcome) {
            SlaCycleOutcomeEnum::OnTime, SlaCycleOutcomeEnum::Breached => true,
            // Cancelling a late request does not undo the delay.
            SlaCycleOutcomeEnum::Cancelled => $overdue,
            // Still open: late already, or waiting for the confirmation.
            null => $overdue || $cycle->resolved_at !== null,
            default => false,
        };

        $breached = $counts && $overdue;
        $late = $breached ? $this->workflow->latePeople($cycle) : collect();
        $resolver = $counts && $cycle->resolved_at ? $cycle->assignments->sortBy('started_at')->last()?->employee : null;

        return [
            'ticket_id' => $cycle->ticket_id,
            'team_id' => $cycle->team_id,
            'team_name' => $cycle->team?->name ?? '—',
            'priority' => $cycle->priority,
            'threshold' => $cycle->success_threshold,
            'ended_at' => $cycle->ended_at,
            'type_name' => $cycle->team?->ticketType?->name ?? '—',
            'counts' => $counts,
            'breached' => $breached,
            'response_breached' => $counts && $cycle->response_breached,
            'attribution' => match (true) {
                ! $breached => null,
                $late->isNotEmpty() => BreachAttributionEnum::Person,
                $cycle->assignments->unique(fn (TicketAssignment $assignment): string => $assignment->employee?->personKey() ?? '')->count() > 1 => BreachAttributionEnum::Handover,
                default => BreachAttributionEnum::Dispatch,
            },
            'late' => $late,
            'resolver' => $resolver,
            'exempted' => $cycle->exempted,
            'cancelled_after_breach' => $cycle->resolution_breached
                && in_array($cycle->outcome, [SlaCycleOutcomeEnum::Cancelled, SlaCycleOutcomeEnum::Rejected], true),
            'reopened' => $counts && isset($next[$cycle->ticket_id.':'.($cycle->cycle_no + 1).':'.$cycle->team_id]),
            'rejections' => $counts ? $cycle->resolution_rejections : 0,
            'satisfaction' => $counts ? $cycle->satisfaction_score : null,
            'resolution_minutes' => $counts && $cycle->resolved_at
                ? max(0, $this->calculator->workingMinutesBetween($cycle->started_at, $cycle->resolved_at, $cycle->workCalendar) - $cycle->paused_minutes)
                : null,
            'resolver_minutes' => $resolver === null ? null : (int) $cycle->assignments
                ->filter(fn (TicketAssignment $assignment): bool => $assignment->employee?->personKey() === $resolver->personKey())
                ->sum(fn (TicketAssignment $assignment): int => $this->workflow->heldMinutes($assignment, $cycle)),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function aggregate(Collection $rows): array
    {
        $counted = $rows->where('counts', true);
        $total = $this->requests($counted);
        $late = $counted->where('breached', true);
        $breached = $this->requests($late);
        $reopened = $this->requests($counted->where('reopened', true));
        $scores = $counted->pluck('satisfaction')->filter();
        $minutes = $counted->pluck('resolution_minutes')->filter(fn ($m) => $m !== null);

        // One owner per request, so the split adds up to the total.
        $owners = $late->groupBy('ticket_id')->map(fn (Collection $group): BreachAttributionEnum => collect([
            BreachAttributionEnum::Person, BreachAttributionEnum::Handover, BreachAttributionEnum::Dispatch,
        ])->first(fn (BreachAttributionEnum $owner): bool => $group->contains('attribution', $owner)));

        return [
            'total' => $total,
            'on_time' => $total - $breached,
            'breached' => $breached,
            'compliance' => $total > 0 ? round(($total - $breached) / $total * 100, 1) : null,
            'target' => $total > 0 ? round($counted->avg('threshold'), 1) : null,
            'response_breached' => $this->requests($counted->where('response_breached', true)),
            'personal_breaches' => $owners->filter(fn ($owner): bool => $owner === BreachAttributionEnum::Person)->count(),
            'handover_breaches' => $owners->filter(fn ($owner): bool => $owner === BreachAttributionEnum::Handover)->count(),
            'dispatch_delays' => $owners->filter(fn ($owner): bool => $owner === BreachAttributionEnum::Dispatch)->count(),
            'exempted' => $this->requests($rows->where('exempted', true)),
            'cancelled_after_breach' => $this->requests($rows->where('cancelled_after_breach', true)),
            'reopened' => $reopened,
            'reopen_rate' => $total > 0 ? round($reopened / $total * 100, 1) : null,
            'rejections' => $counted->sum('rejections'),
            'satisfaction' => $scores->isNotEmpty() ? round($scores->avg(), 2) : null,
            'rated' => $scores->count(),
            'avg_resolution_minutes' => $minutes->isNotEmpty() ? (int) round($minutes->avg()) : null,
        ];
    }

    /**
     * Personal score: requests the person resolved plus those they were
     * late on (they may have handed it over since).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function people(Collection $rows): array
    {
        $people = [];

        foreach ($rows->where('counts', true) as $index => $row) {
            foreach ($row['late']->concat([$row['resolver']])->filter() as $employee) {
                /** @var Employee $employee */
                // One entry per person across their HR records.
                $people[$employee->personKey()] ??= ['employee' => $employee, 'rows' => []];
                $people[$employee->personKey()]['rows'][$index] = $row;
            }
        }

        return collect($people)
            ->map(fn (array $person): array => [
                'name' => $person['employee']->name,
                'company' => $person['employee']->company?->name ?? $person['employee']->company_name,
            ] + $this->personFigures(collect($person['rows']), $person['employee']))
            ->sortBy([['compliance', 'asc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Per company of the people who did the work.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function companies(Collection $rows): array
    {
        return collect($this->people($rows))
            ->groupBy(fn (array $person): string => $person['company'] ?? '—')
            ->map(function (Collection $group, string $company): array {
                $total = $group->sum('total');
                $charged = $group->sum('personal_breaches');

                return [
                    'name' => $company,
                    'people' => $group->count(),
                    'total' => $total,
                    'personal_breaches' => $charged,
                    'compliance' => $total > 0 ? round(($total - $charged) / $total * 100, 1) : null,
                    'target' => $total > 0 ? round($group->avg('target'), 1) : null,
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }
}

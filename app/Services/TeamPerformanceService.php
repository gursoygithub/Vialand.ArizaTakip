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
use Carbon\CarbonImmutable;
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
     * May see performance figures at all: the report and the figures on a
     * person's page. Which teams' figures: teamsVisibleTo().
     */
    public function mayReport(?User $viewer): bool
    {
        return $viewer !== null && ($viewer->hasRole('super_admin')
            || $viewer->can('page_TeamPerformanceReport')
            || app(DelegationService::class)->delegatedTeamIds($viewer, DelegationService::VIEW_REPORT) !== []);
    }

    /**
     * Ids of the teams whose figures the viewer may see; none without the
     * report. Pass them to the person methods below.
     *
     * @return array<int, int>
     */
    public function reportTeamIds(?User $viewer): array
    {
        return $this->mayReport($viewer) ? $this->teamsVisibleTo($viewer)->modelKeys() : [];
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
     * @return array{summary: array<string, mixed>, teams: array<int, array<string, mixed>>, people: array<int, array<string, mixed>>, types: array<int, array<string, mixed>>, priorities: array<int, array<string, mixed>>, categories: array<int, array<string, mixed>>, companies: array<int, array<string, mixed>>, late: array<int, array<string, mixed>>, hold_reasons: array<string, int>}
     */
    public function report(CarbonInterface $from, CarbonInterface $to, User $viewer, array $filters = []): array
    {
        $teamIds = $this->teamIds($viewer, $filters);
        $rows = $this->rows(TicketSlaCycle::query()->whereIn('team_id', $teamIds), $from, $to)
            // Rejected or cancelled in time: nothing to tell about.
            ->filter(fn (array $row): bool => $row['counts'] || $row['exempted'] || $row['cancelled_after_breach'])
            ->values();
        $counted = $rows->where('counts', true);
        $holds = $this->holdsOf($teamIds, $from, $to);

        $split = fn (string $key): array => $counted->groupBy($key)
            ->map(fn (Collection $group, string $name): array => ['name' => $name] + $this->aggregate($group))
            ->sortByDesc('total')->values()->all();

        return [
            'summary' => $this->aggregate($rows) + [
                'teams' => $counted->pluck('team_id')->unique()->count(),
            ] + $this->holdSums($holds),
            'teams' => $rows->groupBy('team_id')
                ->map(fn (Collection $group, int $teamId): array => [
                    'id' => $teamId,
                    'name' => $group->first()['team_name'],
                    'type' => $group->first()['type_name'],
                ] + $this->aggregate($group) + $this->holdSums($holds->where('team_id', $teamId)))
                ->sortBy('name')->values()->all(),
            'types' => $split('type_name'),
            'priorities' => $counted->groupBy(fn (array $row): int => $row['priority']->value)
                ->sortKeysDesc()
                ->map(fn (Collection $group): array => ['name' => $group->first()['priority']->getLabel()] + $this->aggregate($group))
                ->values()->all(),
            'categories' => $split('category'),
            'people' => $this->people($rows, $holds),
            'companies' => $this->companies($rows),
            'late' => $this->lateRequests($rows, $viewer),
            'hold_reasons' => $holds->groupBy(fn (TicketHold $hold): string => $hold->reasonLabel())
                ->map->count()->sortDesc()->all(),
        ];
    }

    /**
     * The same figures month by month, up to the month of $to. What is
     * still open belongs to the running month.
     *
     * @param  array{team_ids?: array<int, int>, ticket_type_id?: int|null}  $filters
     * @return array<int, array{month: CarbonImmutable, running: bool, total: int, breached: int, compliance: ?float, target: ?float}>
     */
    public function trend(CarbonInterface $to, User $viewer, array $filters = [], int $months = 6): array
    {
        $last = CarbonImmutable::parse($to)->startOfMonth();
        $first = $last->subMonths($months - 1);
        $rows = $this->rows(TicketSlaCycle::query()->whereIn('team_id', $this->teamIds($viewer, $filters)), $first, $to)
            ->groupBy(fn (array $row): string => ($row['ended_at'] ?? now())->format('Y-m'));

        return collect(range(0, $months - 1))
            ->map(function (int $offset) use ($first, $rows): array {
                $month = $first->addMonths($offset);
                $figures = $this->aggregate($rows[$month->format('Y-m')] ?? collect());

                return [
                    'month' => $month,
                    'running' => $month->isSameMonth(now()),
                    ...array_intersect_key($figures, array_flip(['total', 'breached', 'compliance', 'target'])),
                ];
            })
            ->all();
    }

    /**
     * @param  array{team_ids?: array<int, int>, ticket_type_id?: int|null}  $filters
     * @return Collection<int, int>
     */
    private function teamIds(User $viewer, array $filters): Collection
    {
        return $this->teamsVisibleTo($viewer)
            ->when(! empty($filters['team_ids']), fn (Collection $teams) => $teams->whereIn('id', $filters['team_ids']))
            ->when($filters['ticket_type_id'] ?? null, fn (Collection $teams, $typeId) => $teams->where('ticket_type_id', $typeId))
            ->pluck('id');
    }

    /**
     * Holds the teams' people started in the period.
     *
     * @param  Collection<int, int>  $teamIds
     * @return Collection<int, TicketHold>
     */
    private function holdsOf(Collection $teamIds, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return TicketHold::query()
            ->whereIn('team_id', $teamIds)
            ->whereBetween('started_at', [$from, $to])
            ->whereHas('ticket')
            ->with(['team.workCalendar', 'employee', 'holdReason'])
            ->get()
            ->toBase();
    }

    /**
     * An open hold counts up to now.
     */
    private function holdMinutes(TicketHold $hold): int
    {
        return $hold->working_minutes
            ?? $this->calculator->workingMinutesBetween($hold->started_at, now(), $hold->team?->clock());
    }

    /**
     * @param  Collection<int, TicketHold>  $holds
     * @return array{holds: int, hold_minutes: int}
     */
    private function holdSums(Collection $holds): array
    {
        return [
            'holds' => $holds->count(),
            'hold_minutes' => (int) $holds->sum(fn (TicketHold $hold): int => $this->holdMinutes($hold)),
        ];
    }

    /**
     * The late requests behind the numbers, longest delay first. A request
     * the viewer may not open is counted, but without its subject and link.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function lateRequests(Collection $rows, User $viewer): array
    {
        $late = $rows->where('breached', true);
        $visible = Ticket::query()
            ->visibleInTeamWorkflow($viewer)
            ->whereKey($late->pluck('ticket_id')->unique()->all())
            ->pluck('id')->flip();

        return $late->groupBy('ticket_id')
            ->map(function (Collection $group, int $ticketId) use ($visible): array {
                $row = $group->sortByDesc('overdue_minutes')->first();
                $people = $group->flatMap(fn (array $r) => $r['late'])->unique(fn (Employee $e): string => $e->personKey())->pluck('name');
                $seen = $visible->has($ticketId);

                return [
                    'ticket_id' => $ticketId,
                    'ticket_no' => $row['ticket_no'],
                    'title' => $seen ? $row['title'] : null,
                    'url' => $seen ? $row['url'] : null,
                    'team' => $group->pluck('team_name')->unique()->implode(', '),
                    'priority' => $row['priority'],
                    'status' => $row['status'],
                    'open' => $group->contains(fn (array $r): bool => $r['ended_at'] === null),
                    'attribution' => $this->ownerOf($group),
                    'people' => $people->all(),
                    'overdue_minutes' => $row['overdue_minutes'],
                    'target_minutes' => $row['target_minutes'],
                ];
            })
            ->sortByDesc('overdue_minutes')->values()->all();
    }

    /**
     * One owner per request, so the split adds up to the total.
     *
     * @param  Collection<int, array<string, mixed>>  $group  late cycles of one request
     */
    private function ownerOf(Collection $group): BreachAttributionEnum
    {
        return collect([BreachAttributionEnum::Person, BreachAttributionEnum::Handover, BreachAttributionEnum::Dispatch])
            ->first(fn (BreachAttributionEnum $owner): bool => $group->contains('attribution', $owner));
    }

    /**
     * One person's figures across every team they worked in, by the same
     * rules as the report.
     *
     * @param  array<int, int>|null  $teamIds  only work done in these teams (reportTeamIds()); null = all
     * @return array{summary: array<string, mixed>, last30: array<string, mixed>, teams: array<int, array<string, mixed>>, priorities: array<int, array<string, mixed>>, holds: array<string, mixed>, holds_last30: array<string, mixed>}
     */
    public function personReport(Employee $employee, ?array $teamIds = null): array
    {
        $rows = $this->personRows($employee, $teamIds)->filter(fn (array $row): bool => $this->isTheirs($row, $employee))->values();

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
            'holds' => $this->holdFigures($employee, null, $teamIds),
            'holds_last30' => $this->holdFigures($employee, $since, $teamIds),
        ];
    }

    /**
     * What each request did to the person's score: the requests behind
     * personReport(). Exempted ones are named, everything else is absent.
     *
     * @param  array<int, int>|null  $teamIds
     * @return array<int, 'late'|'on_time'|'exempted'> by ticket id
     */
    public function personOutcomes(Employee $employee, ?array $teamIds = null): array
    {
        $rows = $this->personRows($employee, $teamIds);
        $theirs = $rows->filter(fn (array $row): bool => $this->isTheirs($row, $employee));
        $late = $theirs->filter(fn (array $row): bool => $this->isLate($row, $employee));

        return $late->pluck('ticket_id')->mapWithKeys(fn (int $id): array => [$id => 'late'])
            ->union($theirs->pluck('ticket_id')->mapWithKeys(fn (int $id): array => [$id => 'on_time']))
            ->union($rows->where('exempted', true)->pluck('ticket_id')->mapWithKeys(fn (int $id): array => [$id => 'exempted']))
            ->all();
    }

    /**
     * Cycles the person held at some time, under any of their HR records.
     *
     * @param  array<int, int>|null  $teamIds
     * @return Collection<int, array<string, mixed>>
     */
    private function personRows(Employee $employee, ?array $teamIds): Collection
    {
        return $this->rows(TicketSlaCycle::query()
            ->when($teamIds !== null, fn (Builder $q) => $q->whereIn('team_id', $teamIds))
            ->whereHas('assignments', fn (Builder $a) => $a->whereIn('employee_id', $employee->personIds())));
    }

    /**
     * Counts for the person: they resolved it or were late on it.
     *
     * @param  array<string, mixed>  $row
     */
    private function isTheirs(array $row, Employee $employee): bool
    {
        return $row['counts'] && ($row['resolver']?->personKey() === $employee->personKey() || $this->isLate($row, $employee));
    }

    /**
     * Holds the person started: how often, how long in working minutes (an
     * open hold counts up to now), how many outlasted the team's alert
     * limit, and the split by reason.
     *
     * @param  array<int, int>|null  $teamIds
     * @return array{count: int, open: int, minutes: int, overdue: int, reasons: array<string, int>}
     */
    public function holdFigures(Employee $employee, ?CarbonInterface $since = null, ?array $teamIds = null): array
    {
        $holds = TicketHold::query()
            ->whereIn('employee_id', $employee->personIds())
            ->when($teamIds !== null, fn (Builder $q) => $q->whereIn('team_id', $teamIds))
            ->whereHas('ticket')
            ->when($since, fn (Builder $q) => $q->where('started_at', '>=', $since))
            ->with(['team.workCalendar', 'holdReason'])
            ->get();

        return [
            'count' => $holds->count(),
            'open' => $holds->whereNull('ended_at')->count(),
            'minutes' => (int) $holds->sum(fn (TicketHold $hold): int => $this->holdMinutes($hold)),
            'overdue' => $holds->whereNotNull('alerted_at')->count(),
            'reasons' => $holds->groupBy(fn (TicketHold $hold): string => $hold->reasonLabel())
                ->map->count()->sortDesc()->all(),
        ];
    }

    /**
     * Requests on the person's plate right now, and those they are late on
     * themselves.
     *
     * @param  array<int, int>|null  $teamIds
     * @return array{active: int, breached: int}
     */
    public function currentWorkload(Employee $employee, ?array $teamIds = null): array
    {
        return $this->workloads($employee->personIds(), $teamIds)[$employee->id] ?? ['active' => 0, 'breached' => 0];
    }

    /**
     * The same for everybody who holds something (or for these records),
     * under every HR record of the person: list and detail read this.
     *
     * @param  array<int, int>|null  $employeeIds
     * @param  array<int, int>|null  $teamIds
     * @return array<int, array{active: int, breached: int}> by employee id
     */
    public function workloads(?array $employeeIds = null, ?array $teamIds = null): array
    {
        $holders = Ticket::query()
            ->whereNotNull('team_id')
            ->whereNotNull('employee_id')
            ->when($employeeIds !== null, fn (Builder $q) => $q->whereIn('employee_id', $employeeIds))
            ->when($teamIds !== null, fn (Builder $q) => $q->whereIn('team_id', $teamIds))
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->pluck('employee_id', 'id');

        $people = Employee::query()
            ->whereKey(Employee::personIdsOf($holders->unique()->values()->all()))
            ->get(['id', 'tc_no'])
            ->keyBy('id');
        $keyOf = fn (int $ticketId): ?string => $people->get($holders[$ticketId])?->personKey();

        $late = TicketSlaCycle::query()
            ->running()
            ->where('exempted', false)
            ->whereIn('ticket_id', $holders->keys())
            ->with(['team.workCalendar', 'workCalendar', 'pauses', 'assignments.employee'])
            ->get()
            // Nobody worked longer than the time that passed.
            ->filter(fn (TicketSlaCycle $cycle): bool => $cycle->started_at->diffInMinutes(now()) > $cycle->targetMinutes()
                && $this->workflow->latePeople($cycle)->contains(fn (Employee $person): bool => $person->personKey() === $keyOf($cycle->ticket_id)))
            ->countBy(fn (TicketSlaCycle $cycle): string => (string) $keyOf($cycle->ticket_id));
        $active = $holders->keys()->countBy(fn (int $ticketId): string => (string) $keyOf($ticketId));

        return $people
            ->map(fn (Employee $person): array => ['active' => $active[$person->personKey()] ?? 0, 'breached' => $late[$person->personKey()] ?? 0])
            ->all();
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
            ->whereHas('ticket')
            ->where(function (Builder $q) use ($from, $to, $open): void {
                $q->where(fn (Builder $ended) => $ended->whereNotNull('ended_at')
                    ->when($from, fn (Builder $w) => $w->where('ended_at', '>=', $from))
                    ->when($to, fn (Builder $w) => $w->where('ended_at', '<=', $to)));

                // "Up to now" is the whole of today: a caller's now() is
                // already a moment ago when it is compared here.
                if ($to === null || $to >= now()->startOfDay()) {
                    $q->orWhere($open);
                }
            })
            ->with(['ticket.topic', 'team.ticketType', 'workCalendar', 'pauses', 'assignments.employee.company'])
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
        $resolver = $counts && $cycle->resolved_at
            ? $cycle->assignments->sortBy([['started_at', 'asc'], ['id', 'asc']])->last()?->employee
            : null;
        $stopped = $cycle->resolved_at ?? $cycle->ended_at ?? $cycle->paused_since ?? now();

        return [
            'ticket_id' => $cycle->ticket_id,
            'ticket_no' => $cycle->ticket?->ticket_no,
            'title' => $cycle->ticket?->title,
            'url' => $cycle->ticket?->panelUrl(Ticket::SECTION_SLA),
            'status' => $cycle->ticket?->status,
            'category' => $cycle->ticket?->topic?->name ?? __('ui.report_no_category'),
            'team_id' => $cycle->team_id,
            'team_name' => $cycle->team?->name ?? '—',
            'priority' => $cycle->priority,
            'threshold' => $cycle->success_threshold,
            'ended_at' => $cycle->ended_at,
            'type_name' => $cycle->team?->ticketType?->name ?? '—',
            'counts' => $counts,
            'breached' => $breached,
            'waiting' => $counts && $cycle->isOpen() && $cycle->resolved_at !== null,
            'open_late' => $breached && $cycle->isOpen() && $cycle->resolved_at === null,
            'target_minutes' => $cycle->resolution_minutes,
            'overdue_minutes' => $breached && $stopped > $cycle->resolution_due_at
                ? $this->calculator->workingMinutesBetween($cycle->resolution_due_at, $stopped, $cycle->clock())
                : 0,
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
            'resolution_minutes' => $counts ? $cycle->worked_minutes ?? $this->workflow->workedMinutes($cycle) : null,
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

        $owners = $late->groupBy('ticket_id')->map(fn (Collection $group): BreachAttributionEnum => $this->ownerOf($group));

        return [
            'total' => $total,
            'on_time' => $total - $breached,
            'breached' => $breached,
            'compliance' => $total > 0 ? round(($total - $breached) / $total * 100, 1) : null,
            'target' => $total > 0 ? round($counted->avg('threshold'), 1) : null,
            'open_late' => $this->requests($counted->where('open_late', true)),
            'waiting' => $this->requests($counted->where('waiting', true)),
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
     * @param  Collection<int, TicketHold>  $holds
     * @return array<int, array<string, mixed>>
     */
    private function people(Collection $rows, Collection $holds): array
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
                'id' => $person['employee']->id,
                'name' => $person['employee']->name,
                'company' => $this->companyOf($person['employee']),
            ] + $this->personFigures(collect($person['rows']), $person['employee'])
                + $this->holdSums($holds->filter(fn (TicketHold $hold): bool => $hold->employee?->personKey() === $person['employee']->personKey())))
            ->sortBy([['compliance', 'asc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    private function companyOf(Employee $employee): string
    {
        return $employee->company?->name ?? $employee->company_name ?? '—';
    }

    /**
     * Per company of the people who did the work. A request two people of
     * one company worked on is one request of that company.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function companies(Collection $rows): array
    {
        $companies = [];

        foreach ($rows->where('counts', true) as $index => $row) {
            foreach ($row['late']->concat([$row['resolver']])->filter() as $employee) {
                /** @var Employee $employee */
                $name = $this->companyOf($employee);
                $companies[$name]['rows'][$index] = $row;
                $companies[$name]['people'][$employee->personKey()] = true;
            }

            foreach ($row['late'] as $employee) {
                $companies[$this->companyOf($employee)]['late'][$row['ticket_id']] = true;
            }
        }

        return collect($companies)
            ->map(function (array $company, string $name): array {
                $total = $this->requests(collect($company['rows']));
                $late = count($company['late'] ?? []);

                return [
                    'name' => $name,
                    'people' => count($company['people']),
                    'total' => $total,
                    'on_time' => $total - $late,
                    'personal_breaches' => $late,
                    'compliance' => $total > 0 ? round(($total - $late) / $total * 100, 1) : null,
                    'target' => round(collect($company['rows'])->avg('threshold'), 1),
                ];
            })
            ->sortByDesc('total')->values()->all();
    }
}

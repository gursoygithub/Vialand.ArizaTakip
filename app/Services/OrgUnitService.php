<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * HR's organization and the teams built on it. Units come from the events
 * feed (hr.organization-node.changed.v1); who works where, and who is the
 * manager, from each person's organizationAssignments.
 */
class OrgUnitService
{
    public const EVENT_TYPE = 'hr.organization-node.changed.v1';

    /**
     * @var Collection<int, Employee>|null
     */
    private ?Collection $people = null;

    /**
     * @var Collection<string, OrgUnit>|null
     */
    private ?Collection $units = null;

    // ── The feed ────────────────────────────────────────────────────────

    /**
     * Stores the newest state of every unit in the messages. Anything else
     * on the feed is passed over.
     *
     * @param  iterable<int, string|null>  $payloads
     * @return int units created or changed
     */
    public function apply(iterable $payloads): int
    {
        $tenant = Str::lower((string) config('hr.kafka.tenant_id'));
        $latest = [];

        foreach ($payloads as $payload) {
            $event = json_decode((string) $payload, true);
            $data = is_array($event) ? ($event['data'] ?? null) : null;

            if (! is_array($data) || ($event['eventType'] ?? null) !== self::EVENT_TYPE || Str::lower((string) ($event['tenantId'] ?? '')) !== $tenant) {
                continue;
            }

            $id = Str::lower((string) ($data['nodeId'] ?? ''));
            $at = $this->instant($event['occurredAt'] ?? null);

            // Messages of the same moment: the later one on the feed wins.
            if (! Str::isUuid($id) || $at === null || (isset($latest[$id]) && $at->lessThan($latest[$id]['at']))) {
                continue;
            }

            $latest[$id] = ['at' => $at, 'data' => $data];
        }

        $known = OrgUnit::query()->get()->keyBy('node_id');
        $changed = 0;

        foreach ($latest as $id => ['at' => $at, 'data' => $data]) {
            $unit = $known->get($id) ?? new OrgUnit(['node_id' => $id]);

            if ($unit->exists && $at->lessThan(CarbonImmutable::parse($unit->hr_event_at, config('app.timezone')))) {
                continue;
            }

            $parent = Str::lower((string) ($data['parentId'] ?? ''));
            $unit->fill([
                'parent_node_id' => Str::isUuid($parent) && $parent !== $id ? $parent : null,
                'name' => Str::limit(trim((string) ($data['name'] ?? '')) ?: $id, 250, ''),
                'is_active' => (bool) ($data['isActive'] ?? true),
            ]);
            $changed += $unit->isDirty() ? 1 : 0;
            $unit->hr_event_at = $at->format('Y-m-d H:i:s.u');
            $unit->save();
        }

        $this->units = null;

        return $changed;
    }

    private function instant(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone')) : null;
        } catch (Throwable) {
            return null;
        }
    }

    // ── Reading the tree ────────────────────────────────────────────────

    /**
     * @return Collection<string, OrgUnit> keyed by node id
     */
    public function units(): Collection
    {
        return $this->units ??= OrgUnit::query()->get()->keyBy('node_id');
    }

    /**
     * Pickers: active units with their place in the tree and head count.
     *
     * @param  array<int, int>  $keep  ids listed even when inactive
     * @return array<int, string>
     */
    public function options(array $keep = []): array
    {
        $heads = [];

        foreach ($this->people() as $employee) {
            foreach ($this->currentNodes($employee) as $node => $isManager) {
                $heads[$node] = ($heads[$node] ?? 0) + 1;
            }
        }

        return $this->units()
            ->filter(fn (OrgUnit $unit): bool => $unit->is_active || in_array($unit->id, $keep, true))
            ->mapWithKeys(fn (OrgUnit $unit): array => [$unit->id => $unit->path($this->units()).' ('.($heads[$unit->node_id] ?? 0).' kişi)'
                .($unit->is_active ? '' : ' ⚠ '.__('ui.employee_inactive_short'))])
            ->sort()
            ->all();
    }

    /**
     * The units themselves, with everything below them when asked.
     *
     * @param  array<int, int|string>  $unitIds
     * @return array<int, string> node ids
     */
    public function nodes(array $unitIds, bool $withSubUnits): array
    {
        $units = $this->units();
        $nodes = $units->whereIn('id', array_map('intval', $unitIds))->keys()->all();

        if (! $withSubUnits) {
            return $nodes;
        }

        $children = $units->groupBy('parent_node_id');
        $queue = $nodes;

        while ($queue !== []) {
            foreach ($children->get(array_shift($queue), collect()) as $child) {
                // Seen already: a loop in HR's data must not hang us.
                if (! in_array($child->node_id, $nodes, true)) {
                    $nodes[] = $child->node_id;
                    $queue[] = $child->node_id;
                }
            }
        }

        return $nodes;
    }

    /**
     * Active people working in the units today, each person once.
     *
     * @param  array<int, string>  $nodes
     * @return Collection<int, Employee>
     */
    public function peopleIn(array $nodes): Collection
    {
        return $this->people()
            ->filter(fn (Employee $employee): bool => array_intersect(array_keys($this->currentNodes($employee)), $nodes) !== [])
            ->unique(fn (Employee $employee): string => $employee->personKey())
            ->sortBy('name')
            ->values();
    }

    /**
     * The managers of the units; where a unit has none, those of the
     * nearest unit above it.
     *
     * @param  array<int, int|string>  $unitIds
     * @return Collection<int, Employee>
     */
    public function managersOf(array $unitIds): Collection
    {
        $units = $this->units();
        $found = collect();

        foreach ($units->whereIn('id', array_map('intval', $unitIds)) as $unit) {
            $seen = [];

            while ($unit !== null && ! isset($seen[$unit->node_id])) {
                $seen[$unit->node_id] = true;
                $managers = $this->people()->filter(fn (Employee $employee): bool => $this->currentNodes($employee)[$unit->node_id] ?? false);

                if ($managers->isNotEmpty()) {
                    $found = $found->merge($managers);

                    break;
                }

                $unit = $unit->parent_node_id !== null ? $units->get($unit->parent_node_id) : null;
            }
        }

        return $found->unique(fn (Employee $employee): string => $employee->personKey())->values();
    }

    /**
     * The person's own managers in HR: the managers of the units they work
     * in today. Where they manage the unit themselves, or it has no manager,
     * those of the nearest unit above. Never the person themselves.
     *
     * @param  array<int, int>  $employeeIds  the person's HR records
     * @return Collection<int, Employee>
     */
    public function managersOfPerson(array $employeeIds): Collection
    {
        $self = $this->people()->whereIn('id', $employeeIds);
        $selfKeys = $self->map(fn (Employee $employee): string => $employee->personKey())->unique()->all();
        $units = $this->units();
        $found = collect();

        foreach ($self as $employee) {
            foreach (array_keys($this->currentNodes($employee)) as $node) {
                $unit = $units->get($node);
                $seen = [];

                while ($unit !== null && ! isset($seen[$unit->node_id])) {
                    $seen[$unit->node_id] = true;
                    $managers = $this->people()->filter(fn (Employee $candidate): bool => ($this->currentNodes($candidate)[$unit->node_id] ?? false)
                        && ! in_array($candidate->personKey(), $selfKeys, true));

                    if ($managers->isNotEmpty()) {
                        $found = $found->merge($managers);

                        break;
                    }

                    $unit = $unit->parent_node_id !== null ? $units->get($unit->parent_node_id) : null;
                }
            }
        }

        return $found->unique(fn (Employee $employee): string => $employee->personKey())->sortBy('name')->values();
    }

    // ── The chart ───────────────────────────────────────────────────────

    /**
     * HR's organization as a tree: active units with their managers, the
     * people working in each (directly and below) and the teams built on
     * them.
     *
     * @return array<int, array{node: string, name: string, managers: array<int, string>, people: int, total: int, teams: array<int, string>, children: array<int, mixed>}>
     */
    public function chart(): array
    {
        $units = $this->units()->filter(fn (OrgUnit $unit): bool => $unit->is_active);
        $people = [];
        $managers = [];

        foreach ($this->people() as $employee) {
            foreach ($this->currentNodes($employee) as $node => $isManager) {
                $people[$node][$employee->personKey()] = true;

                if ($isManager) {
                    $managers[$node][$employee->personKey()] = $employee->name;
                }
            }
        }

        $teams = DB::table('team_org_units')
            ->join('teams', 'teams.id', '=', 'team_org_units.team_id')
            ->join('org_units', 'org_units.id', '=', 'team_org_units.org_unit_id')
            ->where('teams.is_active', true)
            ->whereNull('teams.deleted_at')
            ->get(['org_units.node_id', 'teams.name'])
            ->groupBy('node_id')
            ->map(fn ($rows): array => $rows->pluck('name')->sort()->values()->all());

        $children = $units->groupBy(fn (OrgUnit $unit): string => (string) $unit->parent_node_id);
        $seen = [];

        $build = function (OrgUnit $unit) use (&$build, &$seen, $children, $people, $managers, $teams): array {
            $seen[$unit->node_id] = true;
            $kids = $children->get($unit->node_id, collect())
                ->reject(fn (OrgUnit $child): bool => isset($seen[$child->node_id]))
                ->sortBy('name')
                ->map(fn (OrgUnit $child): array => $build($child))
                ->values()
                ->all();

            $direct = count($people[$unit->node_id] ?? []);

            return [
                'node' => $unit->node_id,
                'name' => $unit->name,
                'managers' => array_values($managers[$unit->node_id] ?? []),
                'people' => $direct,
                'total' => $direct + array_sum(array_column($kids, 'total')),
                'teams' => $teams->get($unit->node_id, []),
                'children' => $kids,
            ];
        };

        return $units
            ->filter(fn (OrgUnit $unit): bool => $unit->parent_node_id === null || ! $units->has($unit->parent_node_id))
            ->sortBy('name')
            ->map(fn (OrgUnit $unit): array => $build($unit))
            ->values()
            ->all();
    }

    /**
     * Who works in the unit today, managers first.
     *
     * @return Collection<int, array{id: int, name: string, manager: bool}>
     */
    public function unitPeople(string $node): Collection
    {
        return $this->people()
            ->filter(fn (Employee $employee): bool => array_key_exists($node, $this->currentNodes($employee)))
            ->unique(fn (Employee $employee): string => $employee->personKey())
            ->map(fn (Employee $employee): array => ['id' => (int) $employee->id, 'name' => $employee->name, 'manager' => (bool) $this->currentNodes($employee)[$node]])
            ->sortBy([['manager', 'desc'], ['name', 'asc']])
            ->values();
    }

    /**
     * The person's managers, level by level: [1 => first-degree, 2 =>
     * second-degree]. A level with nobody ends the chain.
     *
     * @return array<int, Collection<int, Employee>>
     */
    public function managerChain(Employee $employee, int $levels = 2): array
    {
        $chain = [];
        $ids = $employee->personIds();

        for ($level = 1; $level <= $levels; $level++) {
            $managers = $this->managersOfPerson($ids);

            if ($managers->isEmpty()) {
                break;
            }

            $chain[$level] = $managers;
            $ids = $managers->flatMap(fn (Employee $manager): array => $manager->personIds())->unique()->values()->all();
        }

        return $chain;
    }

    /**
     * Everybody managing a unit today (HR records), one per person.
     *
     * @return array<int, int>
     */
    public function managerIds(): array
    {
        return $this->people()
            ->filter(fn (Employee $employee): bool => in_array(true, $this->currentNodes($employee), true))
            ->unique(fn (Employee $employee): string => $employee->personKey())
            ->map(fn (Employee $employee): int => (int) $employee->id)
            ->values()
            ->all();
    }

    /**
     * Whether the person manages a unit today.
     */
    public function isManager(Employee $employee): bool
    {
        foreach ($employee->personRecords() as $record) {
            if (in_array(true, $this->currentNodes($record), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Units the person works in today, with their path.
     *
     * @return array<int, string>
     */
    public function unitsOf(Employee $employee): array
    {
        $units = $this->units();
        $nodes = [];

        foreach ($employee->personRecords() as $record) {
            foreach ($this->currentNodes($record) as $node => $isManager) {
                if (($unit = $units->get($node)) !== null) {
                    $nodes[$node] = $unit->path($units).($isManager ? ' · '.__('ui.org_manager') : '');
                }
            }
        }

        return array_values($nodes);
    }

    // ── Teams ───────────────────────────────────────────────────────────

    /**
     * Brings the members in step with the team's units. Whoever leaves the
     * units leaves the team at once, also when they had been picked by hand
     * (while they were in the unit: "both"); their open requests stay with
     * them and the supervisor is told. People picked by hand from elsewhere
     * stay. People without a company e-mail join too: they get the bell and
     * the phone, only no mail (flagged on the screen).
     *
     * @return array{added: int, removed: int}
     */
    public function syncTeam(Team $team): array
    {
        $unitIds = $team->units()->pluck('org_units.id')->all();
        $sources = DB::table('team_members')->where('team_id', $team->id)->pluck('source', 'employee_id');

        if ($unitIds === [] && $sources->every(fn (string $source): bool => $source === Team::MEMBER_MANUAL)) {
            return ['added' => 0, 'removed' => 0];
        }

        // HR data missing altogether is a fault, not everybody leaving.
        if ($this->people()->isEmpty()) {
            return ['added' => 0, 'removed' => 0];
        }

        $inUnits = $this->peopleIn($this->nodes($unitIds, $team->include_sub_units))->keyBy(fn (Employee $employee): string => $employee->personKey());
        $members = Employee::query()->whereIn('id', $sources->keys())->get(['id', 'name', 'tc_no']);
        $supervisor = $team->supervisor?->personKey();

        $taken = $members->map(fn (Employee $employee): string => $employee->personKey())->push($supervisor)->filter()->all();
        $add = $inUnits
            ->reject(fn (Employee $employee): bool => in_array($employee->personKey(), $taken, true))
            ->pluck('id')
            ->all();

        $new = [];
        $leaving = collect();

        foreach ($members as $member) {
            $source = $sources[$member->id];
            $inUnit = $inUnits->has($member->personKey());

            // Without units nothing is left to follow: a hand pick is again only that.
            $target = match (true) {
                $source === Team::MEMBER_HR => $inUnit && $member->personKey() !== $supervisor ? Team::MEMBER_HR : null,
                $inUnit => Team::MEMBER_BOTH,
                $source === Team::MEMBER_BOTH && $unitIds !== [] => null,
                default => Team::MEMBER_MANUAL,
            };

            if ($target === null) {
                $leaving->push($member);
            } elseif ($target !== $source) {
                $new[$target][] = $member->id;
            }
        }

        DB::transaction(function () use ($team, $add, $new, $leaving): void {
            foreach ($new as $source => $ids) {
                DB::table('team_members')->where('team_id', $team->id)->whereIn('employee_id', $ids)->update(['source' => $source]);
            }

            $team->members()->detach($leaving->pluck('id')->all());
            $team->members()->attach($add, ['source' => Team::MEMBER_HR]);
        });

        $leaving->reject(fn (Employee $member): bool => $member->personKey() === $supervisor)
            ->each(fn (Employee $member) => $this->reportOpenWork($team, $member));

        if ($add !== [] || $leaving->isNotEmpty()) {
            Log::info('Ekip üyeleri İK birimlerine göre güncellendi.', ['team_id' => $team->id, 'added' => count($add), 'removed' => $leaving->count()]);
        }

        return ['added' => count($add), 'removed' => $leaving->count()];
    }

    /**
     * The assignee may finish what they hold without being a member; the
     * supervisor decides whether to hand it over.
     */
    private function reportOpenWork(Team $team, Employee $member): void
    {
        $open = Ticket::query()
            ->where('team_id', $team->id)
            ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD])
            ->where('employee_id', $member->id)
            ->count();
        $users = $open > 0 ? app(DelegationService::class)->supervisorRecipients($team) : collect();

        if ($users->isNotEmpty()) {
            Notification::make()
                ->warning()
                ->title(__('ui.unit_leaver_title', ['name' => $member->name]))
                ->body(__('ui.unit_leaver_body', ['team' => $team->name, 'count' => $open]))
                ->sendToDatabase($users);
        }
    }

    /**
     * @return array{added: int, removed: int}
     */
    public function syncAllTeams(): array
    {
        $total = ['added' => 0, 'removed' => 0];

        Team::query()
            ->where(fn ($query) => $query->has('units')
                ->orWhereIn('id', DB::table('team_members')->where('source', '!=', Team::MEMBER_MANUAL)->select('team_id')))
            ->with('supervisor')
            ->get()
            ->each(function (Team $team) use (&$total): void {
                $result = $this->syncTeam($team);
                $total['added'] += $result['added'];
                $total['removed'] += $result['removed'];
            });

        return $total;
    }

    // ── Internals ───────────────────────────────────────────────────────

    /**
     * @return Collection<int, Employee>
     */
    private function people(): Collection
    {
        return $this->people ??= Employee::query()
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->whereNotNull('organization_assignments')
            ->orderByDesc('id')
            ->get(['id', 'name', 'email', 'status', 'tc_no', 'keycloak_sub', 'personnel_id', 'company_id', 'organization_assignments'])
            ->toBase();
    }

    /**
     * Units the person works in today => whether as its manager.
     *
     * @return array<string, bool>
     */
    private function currentNodes(Employee $employee): array
    {
        $today = today()->toDateString();
        $nodes = [];

        foreach ($employee->organization_assignments ?? [] as $assignment) {
            $node = Str::lower((string) ($assignment['organizationNodeId'] ?? ''));
            $start = substr((string) ($assignment['startDate'] ?? ''), 0, 10);
            $end = substr((string) ($assignment['endDate'] ?? ''), 0, 10);

            if ($node !== '' && ($start === '' || $start <= $today) && ($end === '' || $end >= $today)) {
                $nodes[$node] = ($nodes[$node] ?? false) || (bool) ($assignment['isManager'] ?? false);
            }
        }

        return $nodes;
    }
}

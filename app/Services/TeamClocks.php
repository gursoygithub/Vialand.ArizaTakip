<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Models\Team;
use App\Models\WorkCalendar;
use App\Support\TeamClock;

/**
 * The clock an SLA runs on: the team's people's HR plans when HR plans at
 * least one of them, otherwise the team's calendar. One per team and
 * request (scoped), so a page full of requests reads each team once.
 */
class TeamClocks
{
    /**
     * @var array<string, TeamClock|WorkCalendar|null>
     */
    private array $clocks = [];

    public function __construct(private WorkCalendarService $plans) {}

    /**
     * @param  WorkCalendar|null|false  $fallback  the calendar a request's cycle started with; false = the team's current one
     */
    public function for(?Team $team, WorkCalendar|null|false $fallback = false): TeamClock|WorkCalendar|null
    {
        if ($team === null) {
            return $fallback === false ? null : $fallback;
        }

        $team->loadMissing(['workCalendar', 'members.company', 'supervisor.company']);
        $fallback = $fallback === false ? $team->workCalendar : $fallback;
        $id = $team->id.'|'.($fallback?->id ?? 0);

        if (array_key_exists($id, $this->clocks)) {
            return $this->clocks[$id];
        }

        $people = $team->members
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->push($team->supervisor)
            ->filter()
            ->unique(fn ($employee): string => $employee->personKey());

        $keys = [];
        $unplanned = 0;

        foreach ($people as $employee) {
            if (($key = $this->plans->key($employee)) !== null && $this->plans->hasPlan($employee)) {
                $keys[implode('|', $key)] = $key;
            } else {
                $unplanned++;
            }
        }

        return $this->clocks[$id] = $keys === []
            ? $fallback
            : new TeamClock($team->id, $fallback, array_values($keys), $unplanned);
    }

    public function forget(): void
    {
        $this->clocks = [];
    }
}

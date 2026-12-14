<?php

namespace App\Support;

use App\Enums\SlaCycleOutcomeEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Ticket;
use App\Models\TicketSlaCycle;
use App\Services\TicketWorkflowService;
use App\Services\WorkingTimeCalculator;
use Carbon\CarbonImmutable;

/**
 * What a person should be told about a request's SLA right now. Time is
 * only counted while the request is being worked on: a cancelled or
 * rejected one has no SLA, a resolved or closed one has a result.
 */
class SlaSummary
{
    private ?TicketSlaCycle $cycle;

    public function __construct(
        private Ticket $ticket,
        private TicketWorkflowService $workflow,
        private WorkingTimeCalculator $calculator,
    ) {
        $this->cycle = $ticket->currentCycle;
    }

    public static function for(Ticket $ticket): self
    {
        return app(self::class, ['ticket' => $ticket]);
    }

    /**
     * none (nothing to show), running, paused, on_time, breached, exempted.
     */
    public function state(): string
    {
        return match (true) {
            $this->cycle === null,
            in_array($this->ticket->status, [TaskStatusEnum::CANCELLED, TaskStatusEnum::REJECTED], true) => 'none',
            $this->ticket->isLive() => $this->cycle->isPaused() ? 'paused' : 'running',
            (bool) $this->cycle->exempted => 'exempted',
            (bool) $this->cycle->resolution_breached => 'breached',
            default => 'on_time',
        };
    }

    public function isCounting(): bool
    {
        return in_array($this->state(), ['running', 'paused'], true);
    }

    public function label(): ?string
    {
        return match ($this->state()) {
            'none' => null,
            'running' => TeamTicketResource::remainingLabel($this->remaining()),
            'paused' => $this->remaining() > 0
                ? __('ui.sla_paused_left', ['time' => TeamTicketResource::workingDuration($this->remaining())])
                : __('ui.sla_paused'),
            'exempted' => __('ui.sla_exempted'),
            'breached' => SlaCycleOutcomeEnum::Breached->getLabel(),
            default => SlaCycleOutcomeEnum::OnTime->getLabel(),
        };
    }

    /**
     * success, warning, danger or gray.
     */
    public function tone(): string
    {
        return match ($this->state()) {
            'on_time' => 'success',
            'breached' => 'danger',
            'running' => match (true) {
                (bool) $this->cycle->exempted => 'gray',
                $this->isBreached() => 'danger',
                $this->workflow->elapsedRatio($this->cycle) >= $this->workflow->warningRatio() => 'warning',
                default => 'success',
            },
            default => 'gray',
        };
    }

    public function isBreached(): bool
    {
        if ($this->cycle?->exempted) {
            return false;
        }

        return match ($this->state()) {
            'breached' => true,
            'running' => $this->cycle->resolution_breached || $this->cycle->resolution_due_at->isPast(),
            'paused' => $this->cycle->resolution_breached,
            default => false,
        };
    }

    /**
     * Null once the clock no longer runs. While paused the deadline moves
     * along with the pause, so a countdown to it stands still.
     */
    public function dueAt(): ?CarbonImmutable
    {
        if (! $this->isCounting()) {
            return null;
        }

        $due = $this->cycle->resolution_due_at;

        if ($this->state() !== 'paused') {
            return $due;
        }

        $paused = $this->calculator->workingMinutesBetween($this->cycle->paused_since, CarbonImmutable::now(), $this->cycle->workCalendar);

        return $paused > 0 ? $this->calculator->addWorkingMinutes($due, $paused, $this->cycle->workCalendar) : $due;
    }

    /**
     * @return array{state: string, label: ?string, tone: string, due_at: ?string, breached: bool, remaining_minutes: ?int, percent: ?int}
     */
    public function toArray(): array
    {
        $counting = $this->isCounting();

        return [
            'state' => $this->state(),
            'label' => $this->label(),
            'tone' => $this->tone(),
            'due_at' => $this->dueAt()?->toIso8601String(),
            'breached' => $this->isBreached(),
            'remaining_minutes' => $counting ? $this->remaining() : null,
            'percent' => $counting ? (int) round(min(1.0, $this->workflow->elapsedRatio($this->cycle)) * 100) : null,
        ];
    }

    /**
     * The first response: waiting, met or late; null when there is nothing
     * to show.
     *
     * @return array{state: string, label: string, tone: string}|null
     */
    public function response(): ?array
    {
        if ($this->state() === 'none') {
            return null;
        }

        if ($this->cycle->responded_at !== null) {
            return $this->cycle->response_breached
                ? ['state' => 'late', 'label' => __('ui.sla_response_late'), 'tone' => $this->cycle->exempted ? 'gray' : 'danger']
                : ['state' => 'met', 'label' => __('ui.sla_response_met'), 'tone' => 'success'];
        }

        $now = CarbonImmutable::now();
        $due = $this->cycle->response_due_at;
        $late = $now->greaterThan($due);
        $minutes = $late
            ? -$this->calculator->workingMinutesBetween($due, $now, $this->cycle->workCalendar)
            : $this->calculator->workingMinutesBetween($now, $due, $this->cycle->workCalendar);

        return [
            'state' => $late ? 'overdue' : 'waiting',
            'label' => TeamTicketResource::remainingLabel($minutes),
            'tone' => match (true) {
                (bool) $this->cycle->exempted => 'gray',
                $late => 'danger',
                default => 'success',
            },
        ];
    }

    private function remaining(): int
    {
        return $this->workflow->remainingWorkingMinutes($this->cycle);
    }
}

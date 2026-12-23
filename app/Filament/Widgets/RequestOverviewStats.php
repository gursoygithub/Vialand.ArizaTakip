<?php

namespace App\Filament\Widgets;

use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Ticket;
use App\Models\TicketSlaCycle;
use App\Services\TeamPerformanceService;
use App\Services\TicketWorkflowService;
use App\Settings\GeneralSettings;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dashboard headline for the team model. Every number is limited to the
 * requests the viewer may see (Ticket::scopeVisibleInTeamWorkflow).
 */
class RequestOverviewStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected static ?string $pollingInterval = '60s';

    public const ACTIVE = [
        TaskStatusEnum::OPEN,
        TaskStatusEnum::ASSIGNED,
        TaskStatusEnum::IN_PROGRESS,
        TaskStatusEnum::ON_HOLD,
    ];

    public static function canView(): bool
    {
        return auth()->user()?->can('widget_RequestOverviewStats') ?? false;
    }

    protected function getHeading(): ?string
    {
        return __('ui.dashboard_heading');
    }

    private function visible(): Builder
    {
        return Ticket::query()->visibleInTeamWorkflow(auth()->user());
    }

    protected function getStats(): array
    {
        $user = auth()->user();
        $employeeIds = $user?->employeeIds() ?? [];
        $stillOpen = ['status' => ['values' => array_map(fn (TaskStatusEnum $status): int => $status->value, self::ACTIVE)]];
        $list = fn (string $tab, array $filters = []): string => TeamTicketResource::getUrl('index', ['activeTab' => $tab, ...($filters === [] ? [] : ['tableFilters' => $filters])]);

        $active = $this->visible()->whereIn('status', self::ACTIVE);
        $activeCount = (clone $active)->count();
        $pool = (clone $active)->where('status', TaskStatusEnum::OPEN)->whereNull('employee_id')->count();

        $mine = $employeeIds !== [] ? (clone $active)->whereIn('employee_id', $employeeIds)->count() : 0;
        $mineInProgress = $employeeIds !== [] ? (clone $active)->whereIn('employee_id', $employeeIds)->where('status', TaskStatusEnum::IN_PROGRESS)->count() : 0;

        [$breached, $atRisk] = $this->slaRisk();

        $awaiting = $this->visible()->where('status', TaskStatusEnum::RESOLVED)->where('created_by', $user?->id)->count();

        $month = app(TeamPerformanceService::class)->figuresFor($this->visible(), now()->startOfMonth(), now());
        $compliance = $month['compliance'];
        $satisfaction = $month['satisfaction'];

        return [
            Stat::make(__('ui.dashboard_open'), $activeCount)
                ->description(__('ui.dashboard_open_desc', ['pool' => $pool]))
                ->descriptionIcon('heroicon-o-inbox-stack')
                ->color('primary')
                ->url($list('all', $stillOpen)),

            Stat::make(__('ui.dashboard_mine'), $mine)
                ->description(__('ui.dashboard_mine_desc', ['count' => $mineInProgress]))
                ->descriptionIcon('heroicon-o-user')
                ->color($mine > 0 ? 'warning' : 'gray')
                ->url($employeeIds !== [] ? $list('assigned', $stillOpen) : null),

            Stat::make(__('ui.dashboard_sla'), $breached)
                ->description(__('ui.dashboard_sla_desc', ['count' => $atRisk, 'percent' => app(GeneralSettings::class)->sla_warning_percent]))
                ->descriptionIcon('heroicon-o-fire')
                ->color($breached > 0 ? 'danger' : ($atRisk > 0 ? 'warning' : 'success')),

            Stat::make(__('ui.dashboard_awaiting'), $awaiting)
                ->description(__('ui.dashboard_awaiting_desc'))
                ->descriptionIcon('heroicon-o-hand-thumb-up')
                ->color($awaiting > 0 ? 'warning' : 'gray')
                ->url($list('created', ['status' => ['values' => [TaskStatusEnum::RESOLVED->value]]])),

            Stat::make(__('ui.dashboard_compliance'), $compliance === null ? '—' : '%'.number_format($compliance, 1, ',', '.'))
                ->description(__('ui.dashboard_compliance_desc', ['on' => $month['on_time'], 'total' => $month['total']]))
                ->descriptionIcon('heroicon-o-chart-bar')
                ->color(TeamPerformanceService::tone($compliance, $month['target'], $month['total'])),

            Stat::make(__('ui.dashboard_satisfaction'), $satisfaction === null ? '—' : number_format($satisfaction, 1, ',', '.').' / 5')
                ->description(__('ui.dashboard_satisfaction_desc', ['count' => $month['rated']]))
                ->descriptionIcon('heroicon-o-star')
                ->color('gray'),
        ];
    }

    /**
     * Open requests already past the deadline, and those past the warning percent.
     *
     * @return array{0: int, 1: int}
     */
    private function slaRisk(): array
    {
        $cycles = TicketSlaCycle::query()
            ->running()
            // An approved exemption: the delay no longer counts.
            ->where('exempted', false)
            ->whereIn('ticket_id', $this->visible()->whereIn('status', self::ACTIVE)->select('tickets.id'))
            ->with('workCalendar')
            ->limit(1000)
            ->get();

        $workflow = app(TicketWorkflowService::class);
        $breached = $cycles->filter(fn (TicketSlaCycle $c): bool => $c->resolution_breached || (! $c->isPaused() && $c->resolution_due_at->isPast()))->count();
        $atRisk = $cycles->filter(fn (TicketSlaCycle $c): bool => ! $c->resolution_breached && ! $c->isPaused()
            && $c->resolution_due_at->isFuture()
            && $workflow->elapsedRatio($c) >= $workflow->warningRatio())->count();

        return [$breached, $atRisk];
    }
}

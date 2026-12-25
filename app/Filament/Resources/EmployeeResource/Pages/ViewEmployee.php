<?php

namespace App\Filament\Resources\EmployeeResource\Pages;

use App\Enums\ActiveStatusEnum;
use App\Filament\Concerns\RevealsPhone;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Employee;
use App\Services\TeamPerformanceService;
use App\Services\WorkCalendarService;
use Filament\Infolists;
use Filament\Infolists\Components\Grid;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\IconPosition;
use Illuminate\Support\HtmlString;

class ViewEmployee extends ViewRecord
{
    use RevealsPhone;

    protected static string $resource = EmployeeResource::class;

    public function getTitle(): string
    {
        return (string) $this->getRecord()->name;
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $this->teamInfolist($infolist);
    }

    /**
     * Team model: identity, teams, workload right now and the person's SLA
     * figures from TeamPerformanceService (same rules as the report — only
     * breaches attributed to the person count against them).
     */
    public function teamInfolist(Infolist $infolist): Infolist
    {
        /** @var Employee $record */
        $record = $this->getRecord();
        $service = app(TeamPerformanceService::class);
        // The teams whose figures this viewer sees in the report; none: the
        // page is contact, teams and work plan only.
        $scope = $service->reportTeamIds(auth()->user());
        $everyTeam = auth()->user()?->hasRole('super_admin') || auth()->user()?->can('ticket.view.all');
        $workload = $service->currentWorkload($record, $scope);
        $report = $service->personReport($record, $scope);
        $all = $report['summary'];
        $last30 = $report['last30'];

        $pct = fn (?float $value): string => $value === null ? '—' : '%'.number_format($value, 1, ',', '.');
        $holdText = fn (array $holds): string => $holds['count'] === 0
            ? __('ui.employee_holds_none')
            : __('ui.employee_holds_value', ['count' => $holds['count'], 'time' => TeamTicketResource::workingDuration($holds['minutes'])]);
        $holdHint = fn (array $holds): ?string => $holds['count'] === 0 ? null : collect($holds['reasons'])
            ->map(fn (int $count, string $reason): string => $reason.': '.$count)
            ->push($holds['overdue'] > 0 ? __('ui.employee_holds_overdue', ['count' => $holds['overdue']]) : null)
            ->filter()
            ->implode(' · ');
        $calendar = app(WorkCalendarService::class);
        $plans = $calendar->dayPlans($record) ?? [];
        $planUpdated = $calendar->planUpdatedAt($record);
        $now = $calendar->statusAt($record);

        $tone = fn (array $figures): string => TeamPerformanceService::tone($figures['compliance'], $figures['target'], $figures['total']);

        $summary = match (true) {
            $workload['breached'] > 0 => __('ui.employee_summary_overdue', ['count' => $workload['breached']]),
            $all['total'] === 0 => __('ui.employee_summary_empty'),
            default => __('ui.employee_summary_rates', [
                'last30' => $pct($last30['compliance']),
                'all' => $pct($all['compliance']),
                'target' => $pct($all['target']),
            ]),
        };

        $row = fn (TextEntry $component): array => (array) $component->getContainer()->getState();

        $breakdown = fn (string $name, array $rows, Infolists\Components\Component $first): Infolists\Components\RepeatableEntry => Infolists\Components\RepeatableEntry::make($name)
            ->label('')
            ->state($rows)
            ->columns(4)
            ->grid(2)
            ->schema([
                $first,
                TextEntry::make('ratio')
                    ->label(__('ui.employee_on_time_total'))
                    ->state(fn (TextEntry $component): string => $row($component)['on_time'].' / '.$row($component)['total'])
                    ->color('gray'),
                TextEntry::make('compliance')
                    ->label(__('ui.report_performance'))
                    ->formatStateUsing(fn ($state): string => $pct($state))
                    ->color(fn (TextEntry $component): string => $tone($row($component)))
                    ->badge(),
                TextEntry::make('personal_breaches')
                    ->label(__('ui.report_personal_breaches'))
                    ->color(fn ($state): string => $state > 0 ? 'danger' : 'gray')
                    ->badge(),
            ]);

        return $infolist
            ->schema([
                Section::make(__('ui.employee'))
                    ->icon('heroicon-o-user-circle')
                    ->columns(4)
                    ->compact()
                    ->schema([
                        TextEntry::make('name')
                            ->label(__('ui.name'))
                            ->helperText(fn ($record): ?string => $record->title)
                            ->icon('heroicon-o-user')
                            ->extraAttributes(['style' => 'overflow-wrap:anywhere'])
                            ->weight('bold'),

                        TextEntry::make('email')
                            ->label(__('ui.email'))
                            ->icon('heroicon-o-envelope')
                            // A long address breaks before the @, not inside a word.
                            ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(str_replace('@', '<wbr>@', e($state))))
                            ->extraAttributes(['style' => 'overflow-wrap:anywhere'])
                            ->placeholder(__('ui.email_status_missing')),

                        TextEntry::make('phone')
                            ->label(__('ui.phone'))
                            ->visible(self::maySeePhones())
                            ->state(fn (): ?string => $this->phoneText($record))
                            ->placeholder('—')
                            ->icon(fn (): string => $this->isPhoneRevealed($record) ? 'heroicon-m-eye-slash' : 'heroicon-m-eye')
                            ->iconPosition(IconPosition::After)
                            ->tooltip(fn (): ?string => match (true) {
                                blank($record->phone) => null,
                                $this->isPhoneRevealed($record) => __('ui.phone_hide'),
                                default => __('ui.phone_show'),
                            })
                            ->action(
                                Infolists\Components\Actions\Action::make('toggle_phone')
                                    ->visible(filled($record->phone))
                                    ->action(fn () => $this->togglePhone($record->id)),
                            ),

                        TextEntry::make('company.name')
                            ->label(__('ui.company'))
                            ->icon('heroicon-o-building-office-2')
                            ->extraAttributes(['style' => 'overflow-wrap:anywhere'])
                            ->placeholder($record->company_name ?: '—'),

                        TextEntry::make('status')
                            ->label(__('ui.employee_show_inactive'))
                            ->helperText($record->status === ActiveStatusEnum::INACTIVE && $record->exit_date !== null
                                ? __('ui.employee_left_on', ['date' => $record->exit_date->translatedFormat('d F Y')]) : null)
                            ->badge(),

                        TextEntry::make('team_names')
                            ->label(__('ui.teams'))
                            ->state(EmployeeResource::teamLabels($record))
                            ->badge()
                            ->color('info')
                            ->placeholder('—')
                            ->columnSpan(3),
                    ]),

                Section::make(__('ui.work_plan'))
                    ->description($planUpdated !== null
                        ? __('ui.work_plan_hint', ['time' => $planUpdated->setTimezone(config('app.timezone'))->format('d.m.Y H:i')])
                        : null)
                    ->icon('heroicon-o-calendar-days')
                    ->collapsible()
                    ->schema($plans === [] ? [
                        TextEntry::make('plan_none')->label('')->state(__('ui.work_plan_none'))->color('gray'),
                    ] : [
                        TextEntry::make('plan_now')
                            ->label(__('ui.work_plan_now'))
                            ->state(match ($now) {
                                WorkCalendarService::WORKING => __('ui.availability_working'),
                                WorkCalendarService::LEAVE => __('ui.shift_day_leave'),
                                WorkCalendarService::OFF => __('ui.availability_off'),
                                default => __('ui.availability_no_plan'),
                            })
                            ->helperText($now === WorkCalendarService::OFF ? $calendar->nextShiftLabel($record) : null)
                            ->color(match ($now) {
                                WorkCalendarService::WORKING => 'success',
                                WorkCalendarService::LEAVE => 'warning',
                                default => 'gray',
                            })
                            ->badge(),

                        Infolists\Components\RepeatableEntry::make('work_plan_days')
                            ->label('')
                            ->state(array_map(fn (array $plan): array => [
                                'day' => $plan['date']->translatedFormat('d M D'),
                                'today' => $plan['today'],
                                'label' => $plan['label'],
                                'tone' => $plan['tone'],
                                'intervals' => $plan['intervals'],
                            ], $plans))
                            ->columns(4)
                            ->schema([
                                TextEntry::make('day')
                                    ->label(__('ui.work_plan_day'))
                                    ->weight(fn (TextEntry $component): string => $row($component)['today'] ? 'bold' : 'medium')
                                    ->helperText(fn (TextEntry $component): ?string => $row($component)['today'] ? __('ui.work_plan_today') : null),
                                TextEntry::make('label')
                                    ->label(__('ui.work_plan_shift'))
                                    ->color(fn (TextEntry $component): string => $row($component)['tone'])
                                    ->badge(),
                                TextEntry::make('intervals')
                                    ->label(__('ui.work_plan_intervals'))
                                    ->placeholder('—')
                                    ->columnSpan(2),
                            ]),
                    ]),

                Section::make(__('ui.employee_company_history'))
                    ->description(__('ui.employee_company_history_hint'))
                    ->icon('heroicon-o-building-office-2')
                    ->visible(count($record->personIds()) > 1)
                    ->collapsible()
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('company_history')
                            ->label('')
                            ->state($record->personRecords()->map(fn (Employee $employee): array => [
                                'company' => $employee->company?->name ?? $employee->company_name ?? '—',
                                'title' => $employee->title,
                                'status' => $employee->status,
                                'since' => $employee->created_at,
                                'current' => (int) $employee->id === (int) $record->id,
                            ])->all())
                            ->columns(4)
                            ->schema([
                                TextEntry::make('company')
                                    ->label(__('ui.company'))
                                    ->weight('bold')
                                    ->helperText(fn (TextEntry $component): ?string => $row($component)['current'] ? __('ui.employee_record_shown') : null),
                                TextEntry::make('title')
                                    ->label(__('ui.title'))
                                    ->placeholder('—'),
                                TextEntry::make('status')
                                    ->label(__('ui.status'))
                                    ->badge(),
                                TextEntry::make('since')
                                    ->label(__('ui.employee_record_since'))
                                    ->date(),
                            ]),
                    ]),

                Section::make(__('ui.employee_sla_analysis'))
                    ->description(__('ui.report_people_hint').($everyTeam ? '' : ' '.__('ui.employee_scope_teams')))
                    ->visible($scope !== [])
                    ->icon('heroicon-o-presentation-chart-line')
                    ->collapsible()
                    ->schema([
                        TextEntry::make('summary_sentence')
                            ->label('')
                            ->state($summary)
                            ->columnSpanFull()
                            ->color($workload['breached'] > 0 ? 'danger' : null)
                            ->weight('medium'),

                        Grid::make(3)->schema([
                            Section::make(__('ui.employee_now'))
                                ->description(__('ui.employee_now_hint'))
                                ->compact()
                                ->columnSpan(1)
                                ->schema([
                                    TextEntry::make('held_requests')
                                        ->label(__('ui.employee_requests_on_them'))
                                        ->state($workload['active'])
                                        ->color($workload['active'] > 0 ? 'warning' : 'gray')
                                        ->badge(),
                                    TextEntry::make('overdue_requests')
                                        ->label(__('ui.employee_requests_overdue'))
                                        ->state($workload['breached'])
                                        ->color($workload['breached'] > 0 ? 'danger' : 'gray')
                                        ->badge(),
                                    TextEntry::make('open_holds')
                                        ->label(__('ui.employee_holds_open'))
                                        ->state($report['holds']['open'])
                                        ->color($report['holds']['open'] > 0 ? 'warning' : 'gray')
                                        ->badge(),
                                ]),

                            Section::make(__('ui.employee_last30'))
                                ->description(__('ui.employee_last30_hint'))
                                ->compact()
                                ->columnSpan(1)
                                ->schema([
                                    TextEntry::make('last30_compliance')
                                        ->label(__('ui.report_performance'))
                                        ->state($pct($last30['compliance']))
                                        ->color($tone($last30))
                                        ->weight('bold')
                                        ->badge(),
                                    TextEntry::make('last30_total')
                                        ->label(__('ui.report_sealed'))
                                        ->state($last30['total'])
                                        ->color('gray')
                                        ->badge(),
                                    TextEntry::make('last30_breaches')
                                        ->label(__('ui.report_personal_breaches'))
                                        ->state($last30['personal_breaches'])
                                        ->color($last30['personal_breaches'] > 0 ? 'danger' : 'gray')
                                        ->badge(),
                                    TextEntry::make('last30_holds')
                                        ->label(__('ui.employee_holds'))
                                        ->state($holdText($report['holds_last30']))
                                        ->helperText($holdHint($report['holds_last30'])),
                                ]),

                            Section::make(__('ui.employee_all_time'))
                                ->description(__('ui.employee_all_time_hint'))
                                ->compact()
                                ->columnSpan(1)
                                ->schema([
                                    TextEntry::make('all_compliance')
                                        ->label(__('ui.report_performance'))
                                        ->hint(__('ui.report_compliance_hint', ['on' => $all['on_time'], 'total' => $all['total']]))
                                        ->state($pct($all['compliance']))
                                        ->color($tone($all))
                                        ->weight('bold')
                                        ->badge(),
                                    TextEntry::make('all_target')
                                        ->label(__('ui.employee_sla_goal'))
                                        ->state($pct($all['target']))
                                        ->color('info')
                                        ->badge(),
                                    TextEntry::make('all_resolution')
                                        ->label(__('ui.report_avg_own_time'))
                                        ->state($all['avg_resolution_minutes'] === null ? '—' : TeamTicketResource::workingDuration($all['avg_resolution_minutes'])),
                                    TextEntry::make('all_satisfaction')
                                        ->label(__('ui.report_satisfaction'))
                                        ->state($all['satisfaction'] === null ? '—' : __('ui.employee_satisfaction_value', [
                                            'score' => number_format($all['satisfaction'], 1, ',', '.'),
                                            'count' => $all['rated'],
                                        ])),
                                    TextEntry::make('all_quality')
                                        ->label(__('ui.employee_quality'))
                                        ->state(__('ui.employee_quality_value', ['reopened' => $all['reopened'], 'rejections' => $all['rejections']])),
                                    TextEntry::make('all_holds')
                                        ->label(__('ui.employee_holds'))
                                        ->state($holdText($report['holds']))
                                        ->helperText($holdHint($report['holds'])),
                                ]),
                        ]),
                    ]),

                Section::make(__('ui.employee_team_breakdown'))
                    ->description(__('ui.employee_team_breakdown_hint'))
                    ->icon('heroicon-o-user-group')
                    ->visible($report['teams'] !== [])
                    ->collapsible()
                    ->schema([
                        $breakdown('team_breakdown', $report['teams'], TextEntry::make('name')
                            ->label(__('ui.team'))
                            ->helperText(fn (TextEntry $component): ?string => $row($component)['type'] ?? null)
                            ->weight('bold')),
                    ]),

                Section::make(__('ui.employee_priority_sla'))
                    ->description(__('ui.employee_priority_breakdown_hint'))
                    ->icon('heroicon-o-funnel')
                    ->visible($report['priorities'] !== [])
                    ->collapsible()
                    ->schema([
                        $breakdown('priority_breakdown', $report['priorities'], TextEntry::make('priority')
                            ->label(__('ui.priority'))
                            ->badge()),
                    ]),
            ]);
    }
}

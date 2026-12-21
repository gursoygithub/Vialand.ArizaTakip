<?php

namespace App\Filament\Pages;

use App\Exports\TeamPerformanceExport;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Team;
use App\Services\TeamPerformanceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Performance of the team model: summary, trend, teams, people, the late
 * requests behind the numbers and breakdowns; downloads as Excel and PDF.
 * Supervisors see their own teams; super_admin / ticket.view.all see all.
 */
class TeamPerformanceReport extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 10;

    protected static string $view = 'filament.pages.team-performance-report';

    /**
     * @var array{from?: string, to?: string, team_ids?: array<int, int>, ticket_type_id?: int|null}
     */
    public array $filters = [];

    public static function getNavigationGroup(): ?string
    {
        return __('ui.reports');
    }

    public static function getNavigationLabel(): string
    {
        return __('ui.team_performance_report');
    }

    public function getTitle(): string
    {
        return __('ui.team_performance_report');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->hasRole('super_admin') || $user?->can('page_TeamPerformanceReport')
            || ($user !== null && app(\App\Services\DelegationService::class)->delegatedTeamIds($user, \App\Services\DelegationService::VIEW_REPORT) !== []));
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
            'team_ids' => [],
            'ticket_type_id' => null,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('filters')
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->schema([
                Forms\Components\DatePicker::make('from')->label(__('ui.date_from'))->required()->live(),
                Forms\Components\DatePicker::make('to')->label(__('ui.date_to'))->required()->live(),
                Forms\Components\Select::make('team_ids')
                    ->label(__('ui.teams'))
                    ->multiple()
                    ->options(fn (): array => $this->teams()->pluck('name', 'id')->all())
                    ->placeholder(__('ui.report_all_teams'))
                    ->live(),
                Forms\Components\Select::make('ticket_type_id')
                    ->label(__('ui.ticket_type'))
                    // Only the types of the viewer's teams: the others would always be empty.
                    ->options(fn (): array => $this->teams()->pluck('ticketType')->filter()->sortBy('sort_order')->pluck('name', 'id')->all())
                    ->live(),
            ]);
    }

    /**
     * @return Collection<int, Team>
     */
    private function teams(): Collection
    {
        return app(TeamPerformanceService::class)->teamsVisibleTo(auth()->user());
    }

    /**
     * "Bu ay", "Geçen ay" …: the dates of a named period.
     *
     * @return array<string, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function periods(): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $month = $today->startOfMonth();

        return [
            'this_month' => [$month, $today],
            'last_month' => [$month->subMonth(), $month->subDay()],
            'last_3' => [$month->subMonths(2), $today],
            'this_year' => [$today->startOfYear(), $today],
        ];
    }

    public function usePeriod(string $name): void
    {
        if (([$from, $to] = $this->periods()[$name] ?? [null, null]) && $from !== null) {
            $this->filters['from'] = $from->toDateString();
            $this->filters['to'] = $to->toDateString();
        }
    }

    public function onlyTeam(?int $teamId = null): void
    {
        $this->filters['team_ids'] = $teamId === null ? [] : [$teamId];
    }

    /**
     * Dates entered the wrong way round mean the same period.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(): array
    {
        $dates = [
            CarbonImmutable::parse($this->filters['from'] ?? now()->startOfMonth()),
            CarbonImmutable::parse($this->filters['to'] ?? now()),
        ];
        sort($dates);

        return [$dates[0]->startOfDay(), $dates[1]->endOfDay()];
    }

    /**
     * @return array{team_ids: array<int, int>, ticket_type_id: ?int}
     */
    private function choices(): array
    {
        return [
            'team_ids' => array_map('intval', $this->filters['team_ids'] ?? []),
            'ticket_type_id' => filled($this->filters['ticket_type_id'] ?? null) ? (int) $this->filters['ticket_type_id'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return app(TeamPerformanceService::class)->report(...[...$this->period(), auth()->user(), $this->choices()]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        [$from, $to] = $this->period();
        $user = auth()->user();

        return [
            'report' => $this->report(),
            'trend' => app(TeamPerformanceService::class)->trend($to, $user, $this->choices()),
            'period' => $this->periodLabel(),
            'chosen' => collect($this->periods())->search(fn (array $dates): bool => $dates[0]->isSameDay($from) && $dates[1]->isSameDay($to)),
            'periodNames' => array_keys($this->periods()),
            'minutes' => fn (?int $minutes): string => $minutes === null ? '—' : TeamTicketResource::workingDuration($minutes),
            // The person's own page, for whoever may open every person's.
            'personUrl' => fn (int $id): ?string => $user->hasRole('super_admin') || ($user->can('view_employee') && $user->can('view_all_employees'))
                ? EmployeeResource::getUrl('view', ['record' => $id]) : null,
        ];
    }

    private function periodLabel(): string
    {
        [$from, $to] = $this->period();

        return $from->translatedFormat('d F Y').' – '.$to->translatedFormat('d F Y');
    }

    private function mayDownload(): bool
    {
        return (bool) (auth()->user()?->hasRole('super_admin') || auth()->user()?->can('ticket.export'));
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('downloadExcel')
                    ->label(__('ui.report_download_excel'))
                    ->icon('heroicon-o-table-cells')
                    ->visible(fn (): bool => $this->mayDownload())
                    ->action(fn (): BinaryFileResponse => $this->downloadExcel()),
                Action::make('downloadPdf')
                    ->label(__('ui.report_download_pdf'))
                    ->icon('heroicon-o-document-text')
                    ->visible(fn (): bool => $this->mayDownload())
                    ->action(fn (): StreamedResponse => $this->downloadPdf()),
            ])
                ->label(__('ui.report_download'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->button(),
        ];
    }

    private function export(): TeamPerformanceExport
    {
        abort_unless($this->mayDownload(), 403);

        $choices = $this->choices();
        $teams = $this->teams();

        return new TeamPerformanceExport($this->report(), [
            __('ui.report_period') => $this->periodLabel(),
            __('ui.teams') => $choices['team_ids'] === [] ? __('ui.report_all_teams') : $teams->whereIn('id', $choices['team_ids'])->pluck('name')->implode(', '),
            ...($choices['ticket_type_id'] === null ? [] : [__('ui.ticket_type') => (string) $teams->firstWhere('ticket_type_id', $choices['ticket_type_id'])?->ticketType?->name]),
            __('ui.report_created') => now()->translatedFormat('d F Y H:i'),
        ]);
    }

    private function fileName(string $extension): string
    {
        [$from, $to] = $this->period();

        return "ekip-performans-{$from->toDateString()}_{$to->toDateString()}.{$extension}";
    }

    private function downloadExcel(): BinaryFileResponse
    {
        return Excel::download($this->export(), $this->fileName('xlsx'));
    }

    private function downloadPdf(): StreamedResponse
    {
        $pdf = Pdf::loadView('pdf.team-performance', ['tables' => $this->export()->tables(), 'period' => $this->periodLabel()])
            ->setPaper('a4', 'landscape');

        return response()->streamDownload(fn () => print ($pdf->output()), $this->fileName('pdf'), ['Content-Type' => 'application/pdf']);
    }
}

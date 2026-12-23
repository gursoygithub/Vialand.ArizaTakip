<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\TeamTicketResource;
use App\Models\Ticket;
use App\Support\MyWork;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * "What needs me now" (MyWork): approvals, questions to answer, resolutions to
 * confirm, requests assigned to me and the pool of my teams. Most urgent
 * deadline first.
 */
class MyRequestQueue extends TableWidget
{
    protected static ?int $sort = 2;

    // Listens to the tiles of the welcome card from the start.
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        // Everybody: it only lists the person's own work, so there is
        // nothing to hide (not a Roller box, see filament-shield exclude).
        return auth()->check();
    }

    public function table(Table $table): Table
    {
        return $table
            // The tiles of the welcome card scroll to this id.
            ->heading(new HtmlString('<span id="islerim" style="scroll-margin-top:6rem">'.e(__('ui.dashboard_queue')).'</span>'))
            ->description(__('ui.dashboard_queue_desc'))
            ->query(fn (): Builder => (new MyWork(auth()->user()))->query()
                ->with(['ticketType', 'team', 'currentCycle.workCalendar', 'holdReason']))
            ->defaultSort('sla_deadline')
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->recordUrl(fn (Ticket $record): string => TeamTicketResource::getUrl('view', ['record' => $record]))
            ->columns([
                Tables\Columns\TextColumn::make('ticket_no')
                    ->label(__('ui.ticket_no'))
                    ->description(fn (Ticket $record): ?string => filled($record->title) ? Str::limit($record->title, 50) : null)
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('reason')
                    ->label(__('ui.dashboard_queue_reason'))
                    ->state(fn (Ticket $record): string => self::groupLabel(MyWork::groupOf($record, auth()->user())))
                    ->badge()
                    ->color(fn (Ticket $record): string => match (MyWork::groupOf($record, auth()->user())) {
                        MyWork::CONFIRM => 'success',
                        MyWork::POOL => 'gray',
                        MyWork::ASSIGNED => 'info',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('ticketType.name')
                    ->label(__('ui.ticket_type'))
                    ->badge()
                    ->color(fn (Ticket $record): string => $record->ticketType?->color ?: 'gray'),
                Tables\Columns\TextColumn::make('team.name')
                    ->label(__('ui.team')),
                Tables\Columns\TextColumn::make('priority')
                    ->label(__('ui.priority'))
                    ->badge(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('ui.status'))
                    ->badge(),
                Tables\Columns\TextColumn::make('sla_state')
                    ->label(__('ui.sla_indicator'))
                    ->state(fn (Ticket $record): string => TeamTicketResource::slaLabel($record))
                    ->color(fn (Ticket $record): string => TeamTicketResource::slaColor($record))
                    ->badge(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('group')
                    ->label(__('ui.dashboard_queue_reason'))
                    ->options(array_combine(MyWork::GROUPS, array_map(self::groupLabel(...), MyWork::GROUPS)))
                    ->query(fn (Builder $query, array $data): Builder => in_array($data['value'] ?? null, MyWork::GROUPS, true)
                        ? $query->whereIn('tickets.id', (new MyWork(auth()->user()))->query($data['value'])->select('tickets.id'))
                        : $query),
            ])
            ->emptyStateHeading(__('ui.dashboard_queue_empty'))
            ->emptyStateIcon('heroicon-o-check-circle');
    }

    /**
     * A tile of the welcome card: show only that group.
     */
    #[On('show-work')]
    public function showWork(string $group): void
    {
        $this->tableFilters['group']['value'] = in_array($group, MyWork::GROUPS, true) ? $group : null;
        $this->resetPage();
    }

    private static function groupLabel(string $group): string
    {
        return match ($group) {
            MyWork::APPROVE => __('ui.dashboard_reason_approve'),
            MyWork::ANSWER => __('ui.dashboard_reason_answer'),
            MyWork::CONFIRM => __('ui.dashboard_reason_confirm'),
            MyWork::POOL => __('ui.dashboard_reason_pool'),
            default => __('ui.dashboard_reason_assigned'),
        };
    }
}

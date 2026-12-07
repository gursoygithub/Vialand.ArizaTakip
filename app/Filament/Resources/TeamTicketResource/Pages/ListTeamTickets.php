<?php

namespace App\Filament\Resources\TeamTicketResource\Pages;

use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Ticket;
use App\Support\TicketListTabs;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;

/**
 * Default views (agreement §7): assigned to me, my teams (incl. the pool),
 * opened by me, teams I supervise, and — with permission — everything.
 */
class ListTeamTickets extends ListRecords
{
    protected static string $resource = TeamTicketResource::class;

    /**
     * Statuses a team ticket can have.
     *
     * @var array<int, TaskStatusEnum>
     */
    public const STATUSES = [
        TaskStatusEnum::OPEN,
        TaskStatusEnum::ASSIGNED,
        TaskStatusEnum::IN_PROGRESS,
        TaskStatusEnum::ON_HOLD,
        TaskStatusEnum::RESOLVED,
        TaskStatusEnum::CLOSED,
        TaskStatusEnum::CANCELLED,
        TaskStatusEnum::REJECTED,
    ];

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label(__('ui.new_request')),
        ];
    }

    public function getTabs(): array
    {
        return collect(TicketListTabs::for(auth()->user()))
            ->map(fn (array $tab): Tab => Tab::make($tab['label'])
                ->icon($tab['icon'])
                ->badge(fn (): int => ($tab['scope'])(Ticket::query()->visibleInTeamWorkflow(auth()->user()))->count())
                ->modifyQueryUsing($tab['scope']))
            ->all();
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return TicketListTabs::defaultKey(auth()->user());
    }
}

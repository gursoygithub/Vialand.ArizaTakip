<?php

namespace App\Filament\Widgets;

use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Models\Ticket;
use App\Services\TicketViews;
use App\Support\MyWork;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * "Açtığım Talepler": how far the person's own unfinished requests have
 * come, at a glance. For everybody, only their own requests.
 */
class MyOpenRequests extends Widget
{
    public const SHOWN = 4;

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static string $view = 'filament.widgets.my-open-requests';

    private const FINISHED = [TaskStatusEnum::CLOSED, TaskStatusEnum::CANCELLED, TaskStatusEnum::REJECTED];

    /**
     * Somebody without a team mostly follows their own requests: those come
     * before the list of work.
     */
    public static function getSort(): int
    {
        return auth()->user() !== null && (new MyWork(auth()->user()))->hasTeam() ? 3 : 1;
    }

    public static function canView(): bool
    {
        return auth()->check() && TeamTicketResource::canViewAny();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $open = Ticket::query()->visibleInTeamWorkflow($user)->where('created_by', $user->id)->whereNotIn('status', self::FINISHED);

        return [
            'total' => (clone $open)->count(),
            'requests' => $this->latest(app(TicketViews::class)->withNoteCounts($open, $user)
                ->with(['team', 'employee', 'ticketType'])
                ->latest('updated_at')->latest('id')->limit(self::SHOWN)->get()),
            'allUrl' => TeamTicketResource::getUrl('index', ['activeTab' => 'created', 'tableFilters' => ['status' => ['values' => array_values(array_map(
                fn (TaskStatusEnum $status): int => $status->value,
                array_filter(ListTeamTickets::STATUSES, fn (TaskStatusEnum $status): bool => ! in_array($status, self::FINISHED, true)),
            ))]]]),
            'createUrl' => TeamTicketResource::canCreate() ? TeamTicketResource::getUrl('create') : null,
        ];
    }

    /**
     * @param  Collection<int, Ticket>  $tickets
     * @return array<int, array<string, mixed>>
     */
    private function latest(Collection $tickets): array
    {
        return $tickets->map(fn (Ticket $ticket): array => [
            'ticket' => $ticket,
            'step' => self::step($ticket->status),
            'steps' => [
                ...($ticket->status === TaskStatusEnum::PENDING_APPROVAL ? [__('ui.step_approval')] : [__('ui.step_opened')]),
                __('ui.step_assigned'), __('ui.step_working'), __('ui.step_resolved'),
            ],
            'where' => match (true) {
                $ticket->status === TaskStatusEnum::PENDING_APPROVAL => __('ui.where_approval'),
                $ticket->status === TaskStatusEnum::RESOLVED => __('ui.where_confirm'),
                $ticket->employee !== null => $ticket->employee->name.' · '.$ticket->team?->name,
                default => __('ui.where_pool', ['team' => $ticket->team?->name]),
            },
        ])->all();
    }

    /**
     * How many of the four steps are reached.
     */
    public static function step(TaskStatusEnum $status): int
    {
        return match ($status) {
            TaskStatusEnum::PENDING_APPROVAL, TaskStatusEnum::OPEN => 1,
            TaskStatusEnum::ASSIGNED => 2,
            TaskStatusEnum::IN_PROGRESS, TaskStatusEnum::ON_HOLD => 3,
            default => 4,
        };
    }
}

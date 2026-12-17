<?php

namespace App\Filament\Resources\TeamTicketResource\Pages;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamResource;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\DelegationService;
use App\Services\TicketActionRules;
use App\Services\TicketWorkflowService;
use App\Support\TicketListTabs;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
        TaskStatusEnum::PENDING_APPROVAL,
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
            $this->handOverAllAction(),
            $this->releaseMineAction(),
        ];
    }

    /**
     * Work in hand (assigned or being worked on) of the given person ids.
     */
    private static function inHand(array $employeeIds): Builder
    {
        return Ticket::query()
            ->whereNotNull('team_id')
            ->whereIn('employee_id', $employeeIds === [] ? [0] : $employeeIds)
            ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS]);
    }

    /**
     * Supervisors and delegates: everything one person has in hand on their
     * teams, to somebody else or back to the pool (leave).
     */
    private function handOverAllAction(): Actions\Action
    {
        $user = auth()->user();
        $delegations = app(DelegationService::class);
        $teamIds = fn (): array => $user?->hasRole('super_admin')
            ? Team::query()->pluck('id')->all()
            : $delegations->managedTeamIds($user);

        return Actions\Action::make('handOverAll')
            ->label(__('ui.handover_all'))
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->visible(fn (): bool => $user !== null && $teamIds() !== [])
            ->modalDescription(__('ui.handover_all_help'))
            ->form([
                Forms\Components\Select::make('from')
                    ->label(__('ui.handover_from'))
                    ->options(fn (): array => Employee::query()
                        ->with('company')
                        ->whereIn('id', Ticket::query()->whereIn('team_id', $teamIds())
                            ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS])->select('employee_id'))
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)
                            .' · '.self::inHand($employee->personIds())->whereIn('team_id', $teamIds())->count()])
                        ->all())
                    ->searchable()
                    ->required(),
                Forms\Components\Radio::make('target')
                    ->label(__('ui.handover_target'))
                    ->options(['pool' => __('ui.handover_target_pool'), 'person' => __('ui.handover_target_person')])
                    ->default('pool')
                    ->live()
                    ->required(),
                Forms\Components\Select::make('to')
                    ->label(__('ui.handover_to'))
                    ->options(fn (Forms\Get $get): array => Employee::query()
                        ->with('company')
                        ->where('status', ActiveStatusEnum::ACTIVE)
                        ->onePerPerson()
                        ->where(fn ($q) => $q->whereIn('id', DB::table('team_members')->whereIn('team_id', $teamIds())->select('employee_id'))
                            ->orWhereIn('id', Team::query()->whereIn('id', $teamIds())->whereNotNull('supervisor_employee_id')->select('supervisor_employee_id')))
                        ->whereKeyNot($get('from') ? (Employee::query()->find($get('from'))?->personIds() ?: [0]) : [0])
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TicketActionRules::assigneeLabel($employee)])
                        ->all())
                    ->searchable()
                    ->visible(fn (Forms\Get $get): bool => $get('target') === 'person')
                    ->required(fn (Forms\Get $get): bool => $get('target') === 'person'),
                Forms\Components\TextInput::make('reason')
                    ->label(__('ui.handover_reason'))
                    ->default(__('ui.handover_reason_default'))
                    ->required()
                    ->maxLength(200),
            ])
            ->action(function (array $data) use ($user): void {
                $from = Employee::query()->findOrFail($data['from']);
                $to = $data['target'] === 'person' ? Employee::query()->findOrFail($data['to']) : null;

                $this->reportHandOver(app(TicketWorkflowService::class)->handOverAll($from, $user, $to, $data['reason']));
            });
    }

    /**
     * The holder gives back everything in hand before leave.
     */
    private function releaseMineAction(): Actions\Action
    {
        $user = auth()->user();
        $count = fn (): int => $user ? self::inHand($user->employeeIds())->count() : 0;

        return Actions\Action::make('releaseMine')
            ->label(__('ui.release_mine'))
            ->icon('heroicon-o-arrow-uturn-down')
            ->color('gray')
            ->visible(fn (): bool => $count() > 0)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => __('ui.release_mine_help', ['count' => $count()]))
            ->form([
                Forms\Components\TextInput::make('reason')
                    ->label(__('ui.handover_reason'))
                    ->default(__('ui.handover_reason_default'))
                    ->required()
                    ->maxLength(200),
            ])
            ->action(function (array $data) use ($user): void {
                $this->reportHandOver(app(TicketWorkflowService::class)->handOverAll($user->employee, $user, null, $data['reason']));
            });
    }

    /**
     * @param  array{done: array<int, string>, skipped: array<string, string>}  $result
     */
    private function reportHandOver(array $result): void
    {
        $skipped = collect($result['skipped'])->map(fn (string $why, string $no): string => "{$no}: {$why}")->implode(' · ');

        Notification::make()
            ->title($result['done'] === [] ? __('ui.handover_none') : __('ui.handover_result', ['done' => count($result['done'])]))
            ->body($skipped !== '' ? __('ui.handover_result_skipped', ['list' => $skipped]) : null)
            ->status($result['done'] === [] ? 'warning' : 'success')
            ->persistent()
            ->send();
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

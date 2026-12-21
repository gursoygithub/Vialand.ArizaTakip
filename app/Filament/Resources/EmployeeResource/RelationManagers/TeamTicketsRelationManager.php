<?php

namespace App\Filament\Resources\EmployeeResource\RelationManagers;

use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\ApprovalService;
use App\Services\TeamPerformanceService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Team-model requests the employee is involved in (holds or held, opened,
 * supervises the team of, approves, or is kept informed on), limited to what
 * the viewer may see in the request screens, with what each one did to the
 * person's score.
 */
class TeamTicketsRelationManager extends RelationManager
{
    protected static string $relationship = 'tickets';

    protected static ?string $icon = 'heroicon-o-inbox-stack';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('ui.requests');
    }

    protected function getTableHeading(): string|Htmlable|null
    {
        return __('ui.employee_requests_heading');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TeamTicketResource::canViewAny();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public const INVOLVEMENTS = ['holder', 'resolver', 'previously', 'requester', 'supervisor', 'approver', 'watcher'];

    private const DONE = [TaskStatusEnum::RESOLVED, TaskStatusEnum::CLOSED];

    /**
     * Facts about the owner, read once per request.
     *
     * @var array<string, mixed>
     */
    private array $memo = [];

    private function description(): string
    {
        $user = auth()->user();

        return __('ui.employee_requests_hint')
            .($user?->hasRole('super_admin') || $user?->can('ticket.view.all') ? '' : ' '.__('ui.employee_requests_partial'));
    }

    /**
     * @return array<int, int>
     */
    private function personIds(): array
    {
        return $this->memo['ids'] ??= $this->getOwnerRecord()->personIds();
    }

    /**
     * Teams whose figures the viewer may see, as in the report.
     *
     * @return array<int, int>
     */
    private function scope(): array
    {
        return $this->memo['scope'] ??= app(TeamPerformanceService::class)->reportTeamIds(auth()->user());
    }

    /**
     * @return array<int, 'late'|'on_time'|'exempted'>
     */
    private function outcomes(): array
    {
        return $this->memo['outcomes'] ??= app(TeamPerformanceService::class)->personOutcomes($this->getOwnerRecord(), $this->scope());
    }

    /**
     * @return array<int, true>
     */
    private function toApprove(): array
    {
        return $this->memo['approvals'] ??= app(ApprovalService::class)
            ->ticketIdsAsked($this->personIds(), $this->requesterUserIds())
            ->pluck('ticket_id')->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
    }

    protected function getTableQuery(): Builder
    {
        return Ticket::query()
            ->visibleInTeamWorkflow(auth()->user())
            ->where(function (Builder $query): void {
                foreach (self::INVOLVEMENTS as $involvement) {
                    $query->orWhere(fn (Builder $q) => $this->applyInvolvement($q, $involvement));
                }
            });
    }

    private function applyInvolvement(Builder $query, string $involvement): Builder
    {
        $employeeIds = $this->personIds();

        return match ($involvement) {
            // The same requests as "Üzerindeki Talep" on the page.
            'holder' => $query->whereIn('employee_id', $employeeIds)->whereIn('status', TeamPerformanceService::ACTIVE_STATUSES),
            'resolver' => $query->whereIn('employee_id', $employeeIds)->whereIn('status', self::DONE),
            'previously' => $query
                ->whereHas('assignments', fn (Builder $a) => $a->whereIn('employee_id', $employeeIds))
                ->where(fn (Builder $q) => $q->whereNull('employee_id')->orWhereNotIn('employee_id', $employeeIds)
                    ->orWhereNotIn('status', [...TeamPerformanceService::ACTIVE_STATUSES, ...self::DONE])),
            'requester' => $query->whereIn('created_by', $this->requesterUserIds()),
            // The team's side sees a request only once it is approved.
            'supervisor' => $query->where('status', '!=', TaskStatusEnum::PENDING_APPROVAL)
                ->whereIn('team_id', Team::query()->whereIn('supervisor_employee_id', $employeeIds)->select('id')),
            'approver' => $query->whereIn('id', app(ApprovalService::class)->ticketIdsAsked($employeeIds, $this->requesterUserIds())),
            'watcher' => $query->whereIn('id', DB::table('ticket_watchers')->whereIn('employee_id', $employeeIds)->select('ticket_id')),
        };
    }

    /**
     * Panel accounts of this person (by TC or by any record's e-mail).
     *
     * @return array<int, int>
     */
    private function requesterUserIds(): array
    {
        return $this->memo['users'] ??= $this->getOwnerRecord()->personUserIds();
    }

    /**
     * @return array<int, string>
     */
    private function involvementsOf(Ticket $record): array
    {
        $employeeIds = $this->personIds();
        $theirs = in_array((int) $record->employee_id, $employeeIds, true);
        $holds = $theirs && $record->isLive();
        $resolved = $theirs && in_array($record->status, self::DONE, true);

        return array_values(array_filter([
            $holds ? __('ui.employee_request_on_them') : null,
            $resolved ? __('ui.employee_involvement_resolver') : null,
            ! $holds && ! $resolved && $record->assignments->isNotEmpty() ? __('ui.employee_request_previously') : null,
            in_array((int) $record->created_by, $this->requesterUserIds(), true) ? __('ui.employee_involvement_requester') : null,
            $record->status !== TaskStatusEnum::PENDING_APPROVAL && in_array((int) $record->team?->supervisor_employee_id, $employeeIds, true) ? __('ui.employee_involvement_supervisor') : null,
            isset($this->toApprove()[$record->id]) ? __('ui.employee_involvement_approver') : null,
            $record->watchers->isNotEmpty() ? __('ui.employee_involvement_watcher') : null,
        ]));
    }

    public function table(Table $table): Table
    {
        $employeeIds = $this->personIds();
        $outcomeLabels = [
            'late' => __('ui.employee_outcome_late'),
            'on_time' => __('ui.report_on_time'),
            'exempted' => __('ui.employee_outcome_exempted'),
        ];

        return $table
            ->description($this->description())
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'ticketType', 'team', 'employee', 'currentCycle.workCalendar',
                'assignments' => fn ($a) => $a->whereIn('employee_id', $employeeIds),
                'watchers' => fn ($w) => $w->whereKey($employeeIds),
            ]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('ticket_no')
                    ->label(__('ui.ticket_no'))
                    ->weight('bold')
                    ->description(fn (Ticket $record): ?string => filled($record->title) ? Str::limit($record->title, 60) : null)
                    ->tooltip(fn (Ticket $record): ?string => filled($record->title) && mb_strlen($record->title) > 60 ? $record->title : null)
                    ->searchable(['ticket_no', 'title']),

                Tables\Columns\TextColumn::make('ticketType.name')
                    ->label(__('ui.ticket_type'))
                    ->badge()
                    ->color(fn (Ticket $record): string => $record->ticketType?->color ?: 'gray')
                    ->icon(fn (Ticket $record): ?string => $record->ticketType?->icon),

                Tables\Columns\TextColumn::make('team.name')
                    ->label(__('ui.team')),

                Tables\Columns\TextColumn::make('priority')
                    ->label(__('ui.priority'))
                    ->badge()
                    ->sortable(),

                Tables\Columns\TextColumn::make('status')
                    ->label(__('ui.status'))
                    ->badge()
                    ->sortable(),

                Tables\Columns\TextColumn::make('holder')
                    ->label(__('ui.employee_request_holder'))
                    ->state(fn (Ticket $record): string => in_array((int) $record->employee_id, $employeeIds, true)
                        ? ($record->isLive() ? __('ui.employee_request_on_them') : __('ui.employee_request_this_person'))
                        : ($record->employee?->name ?? ($record->isLive() ? __('ui.request_in_pool') : '—')))
                    ->color(fn (Ticket $record): string => in_array((int) $record->employee_id, $employeeIds, true) ? 'primary' : 'gray')
                    ->badge(),

                Tables\Columns\TextColumn::make('involvement')
                    ->label(__('ui.employee_involvement'))
                    ->state(fn (Ticket $record): array => $this->involvementsOf($record))
                    ->badge()
                    ->color('info'),

                Tables\Columns\TextColumn::make('sla_state')
                    ->label(__('ui.employee_team_sla'))
                    ->state(fn (Ticket $record): string => TeamTicketResource::slaLabel($record))
                    ->color(fn (Ticket $record): string => TeamTicketResource::slaColor($record))
                    ->icon('heroicon-o-clock')
                    ->badge(),

                // Empty: does not count for this person (yet).
                Tables\Columns\TextColumn::make('outcome')
                    ->visible(fn (): bool => $this->scope() !== [])
                    ->label(__('ui.employee_outcome'))
                    ->tooltip(__('ui.employee_outcome_hint'))
                    ->state(fn (Ticket $record): ?string => $outcomeLabels[$this->outcomes()[$record->id] ?? ''] ?? null)
                    ->placeholder('—')
                    ->color(fn (Ticket $record): string => match ($this->outcomes()[$record->id] ?? null) {
                        'late' => 'danger',
                        'on_time' => 'success',
                        default => 'gray',
                    })
                    ->badge(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('ui.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('involvement')
                    ->label(__('ui.employee_involvement'))
                    ->options([
                        'holder' => __('ui.employee_request_on_them'),
                        'resolver' => __('ui.employee_involvement_resolver'),
                        'previously' => __('ui.employee_request_previously'),
                        'requester' => __('ui.employee_involvement_requester'),
                        'supervisor' => __('ui.employee_involvement_supervisor'),
                        'approver' => __('ui.employee_involvement_approver'),
                        'watcher' => __('ui.employee_involvement_watcher'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $this->applyInvolvement($query, $data['value'])
                        : $query),
                Tables\Filters\SelectFilter::make('outcome')
                    ->visible(fn (): bool => $this->scope() !== [])
                    ->label(__('ui.employee_outcome'))
                    ->options($outcomeLabels)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereKey(array_keys($this->outcomes(), $data['value'], true))
                        : $query),
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('ui.status'))
                    ->multiple()
                    ->options(collect(ListTeamTickets::STATUSES)
                        ->mapWithKeys(fn (TaskStatusEnum $status): array => [$status->value => $status->getLabel()])
                        ->all()),
                Tables\Filters\SelectFilter::make('priority')
                    ->label(__('ui.priority'))
                    ->multiple()
                    ->options(TaskPriorityEnum::class),
                Tables\Filters\Filter::make('active')
                    ->label(__('ui.employee_request_active_only'))
                    ->query(fn (Builder $query) => $query->whereIn('status', TeamPerformanceService::ACTIVE_STATUSES)),
            ])
            ->recordUrl(fn (Ticket $record): string => $record->panelUrl())
            ->emptyStateHeading(__('ui.employee_requests_empty'))
            ->emptyStateIcon('heroicon-o-inbox');
    }
}

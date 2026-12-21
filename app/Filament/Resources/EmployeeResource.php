<?php

namespace App\Filament\Resources;

use App\Enums\ActiveStatusEnum;
use App\Filament\Resources\EmployeeResource\Pages;
use App\Filament\Resources\EmployeeResource\RelationManagers;
use App\Models\Employee;
use App\Models\Team;
use App\Services\TeamPerformanceService;
use App\Support\CompanyEmail;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class EmployeeResource extends Resource
{
    protected static string $viewAllPermission = 'view_all_employees';

    protected static ?string $model = Employee::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('ui.employee');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ui.employees');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.user_management');
    }

    public static function getNavigationBadge(): ?string
    {
        // As many as the list opens with.
        return (string) static::getEloquentQuery()->where('status', ActiveStatusEnum::ACTIVE)->count();
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        return static::teamTable($table);
    }

    /**
     * Team-model list: teams, requests on the person's plate and how many of
     * those are past their SLA. Performance lives on the detail page.
     */
    public static function teamTable(Table $table): Table
    {
        // Performance is for those who may see the report, and only for the
        // teams they see there.
        $scope = app(TeamPerformanceService::class)->reportTeamIds(auth()->user());

        // Read once per request, and only when a column or filter asks.
        $memo = [];
        $teams = function () use (&$memo): array {
            return $memo['teams'] ??= static::teamsByPerson();
        };
        $loads = function () use (&$memo, $scope): array {
            return $memo['loads'] ??= app(TeamPerformanceService::class)->workloads(null, $scope);
        };
        $load = fn (string $figure) => fn (Employee $record): int => $loads()[$record->id][$figure] ?? 0;
        $having = fn (string $figure): array => array_keys(array_filter($loads(), fn (array $row): bool => $row[$figure] > 0));
        $byLoad = fn (string $figure) => function (Builder $query, string $direction) use ($loads, $figure): Builder {
            $cases = collect($loads())->groupBy($figure, true)->filter(fn ($rows, $count): bool => $count > 0)
                ->map(fn ($rows, $count): string => 'when employees.id in ('.$rows->keys()->map(fn ($id): int => (int) $id)->implode(',').') then '.(int) $count);

            return ($cases->isEmpty() ? $query : $query->orderByRaw('case '.$cases->implode(' ').' else 0 end '.($direction === 'desc' ? 'desc' : 'asc')))
                ->orderBy('employees.name');
        };

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('company'))
            ->defaultSort('name')
            ->paginated([10, 25, 50])
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('ui.name'))
                    ->description(fn (Employee $record): ?string => $record->title)
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('email')
                    ->label(__('ui.email'))
                    ->placeholder(__('ui.email_status_missing'))
                    ->icon(fn (Employee $record): ?string => CompanyEmail::isCorporate($record->email) ? null : 'heroicon-m-exclamation-triangle')
                    ->color(fn (Employee $record): ?string => match (CompanyEmail::status($record->email)) {
                        CompanyEmail::CORPORATE => null,
                        CompanyEmail::PERSONAL => 'warning',
                        default => 'danger',
                    })
                    ->tooltip(fn (Employee $record): ?string => match (CompanyEmail::status($record->email)) {
                        CompanyEmail::PERSONAL => __('ui.email_status_personal_hint'),
                        CompanyEmail::INVALID => __('ui.email_status_invalid_hint'),
                        CompanyEmail::MISSING => __('ui.email_status_missing_hint'),
                        default => null,
                    })
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('company.name')
                    ->label(__('ui.company'))
                    ->icon('heroicon-o-building-office-2')
                    ->placeholder(fn (Employee $record): string => $record->company_name ?: '—')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('team_count')
                    ->label(__('ui.teams'))
                    ->state(fn (Employee $record): int => count(static::teamLabels($record, $teams())))
                    ->formatStateUsing(fn (int $state, Employee $record): string => static::teamCountLabel($state, $record, $teams()))
                    ->tooltip(fn (Employee $record): ?string => implode("\n", static::teamLabels($record, $teams())) ?: null)
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'info' : 'gray'),
                Tables\Columns\TextColumn::make('held_requests_count')
                    ->label(__('ui.employee_requests_on_them'))
                    ->visible($scope !== [])
                    ->state($load('active'))
                    ->badge()
                    ->color(fn ($state) => $state > 0 ? 'warning' : 'gray')
                    ->sortable(query: $byLoad('active')),
                Tables\Columns\TextColumn::make('overdue_requests_count')
                    ->label(__('ui.employee_requests_overdue'))
                    ->visible($scope !== [])
                    ->tooltip(__('ui.employee_requests_overdue_hint'))
                    ->state($load('breached'))
                    ->badge()
                    ->color(fn ($state) => $state > 0 ? 'danger' : 'gray')
                    ->sortable(query: $byLoad('breached')),
            ])
            ->filters([
                // Old HR records of people who moved company are kept as
                // history; the list shows current records unless asked.
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('ui.employee_show_inactive'))
                    ->options(ActiveStatusEnum::class)
                    ->default(ActiveStatusEnum::ACTIVE->value),
                Tables\Filters\SelectFilter::make('email_status')
                    ->label(__('ui.email_status'))
                    ->options(self::emailStatusOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->emailStatus($data['value'])
                        : $query),
                Tables\Filters\SelectFilter::make('company_id')
                    ->label(__('ui.company'))
                    ->relationship('company', 'name')
                    ->multiple()
                    ->searchable()
                    ->preload(),
                Tables\Filters\SelectFilter::make('team')
                    ->label(__('ui.team'))
                    ->options(fn (): array => Team::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->multiple()
                    ->query(fn (Builder $query, array $data) => $query->when($data['values'] ?? [], fn (Builder $q, array $teamIds) => $q
                        ->whereKey(Employee::personIdsOf(Employee::query()
                            ->whereHas('teams', fn (Builder $t) => $t->whereIn('teams.id', $teamIds))
                            ->orWhereHas('supervisedTeams', fn (Builder $t) => $t->whereIn('id', $teamIds))
                            ->pluck('id')->all())))),
                Tables\Filters\Filter::make('busy')
                    ->visible($scope !== [])
                    ->label(__('ui.employee_filter_busy'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey($having('active'))),
                Tables\Filters\Filter::make('overdue')
                    ->visible($scope !== [])
                    ->label(__('ui.employee_filter_overdue'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey($having('breached'))),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function emailStatusOptions(): array
    {
        return [
            CompanyEmail::CORPORATE => __('ui.email_status_corporate'),
            CompanyEmail::PERSONAL => __('ui.email_status_personal'),
            CompanyEmail::INVALID => __('ui.email_status_invalid'),
            CompanyEmail::MISSING => __('ui.email_status_missing'),
            'duplicate' => __('ui.email_status_duplicate'),
        ];
    }

    /**
     * Teams of every person who has one, over all their HR records.
     *
     * @return array<string, array<int, array{name: string, supervises: bool, active: bool}>> by person key and team id
     */
    private static function teamsByPerson(): array
    {
        $people = [];

        Team::query()
            ->with(['members' => fn ($query) => $query->select('employees.id', 'employees.tc_no'), 'supervisor:id,tc_no'])
            ->orderBy('name')
            ->get()
            ->each(function (Team $team) use (&$people): void {
                foreach ($team->members as $member) {
                    $people[$member->personKey()][$team->id] = ['name' => $team->name, 'supervises' => false, 'active' => $team->is_active];
                }

                if ($team->supervisor !== null) {
                    $people[$team->supervisor->personKey()][$team->id] = ['name' => $team->name, 'supervises' => true, 'active' => $team->is_active];
                }
            });

        return $people;
    }

    /**
     * "4 ekip · 2 amir" — names are in the tooltip and on the detail page.
     *
     * @param  array<string, array<int, array{name: string, supervises: bool, active: bool}>>|null  $teams
     */
    public static function teamCountLabel(int $count, Employee $employee, ?array $teams = null): string
    {
        $supervised = count(array_filter(($teams ?? static::teamsByPerson())[$employee->personKey()] ?? [], fn (array $team): bool => $team['supervises']));

        return $supervised > 0
            ? __('ui.employee_team_count_supervised', ['count' => $count, 'supervised' => $supervised])
            : __('ui.employee_team_count', ['count' => $count]);
    }

    /**
     * Team names, supervised and switched-off ones marked.
     *
     * @param  array<string, array<int, array{name: string, supervises: bool, active: bool}>>|null  $teams
     * @return array<int, string>
     */
    public static function teamLabels(Employee $employee, ?array $teams = null): array
    {
        return collect(($teams ?? static::teamsByPerson())[$employee->personKey()] ?? [])
            ->map(function (array $team): string {
                $marks = array_filter([$team['supervises'] ? __('ui.supervisor') : null, $team['active'] ? null : __('ui.employee_team_inactive')]);

                return $team['name'].($marks === [] ? '' : ' ('.implode(', ', $marks).')');
            })
            ->values()
            ->all();
    }

    /**
     * May see everybody on the personnel screens (not only the records
     * they entered themselves).
     */
    public static function seesEverybody(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->hasRole('super_admin') || ($user?->can(static::$viewAllPermission) && parent::canViewAny()));
    }

    /**
     * People of the teams the user supervises, themselves included.
     * Supervisors open these without any personnel right; delegates do not.
     *
     * @return array<int, int> employee ids, every HR record of each person
     */
    private static function supervisedPersonIds(): array
    {
        $user = auth()->user();

        if ($user === null) {
            return [];
        }

        // Asked for every row of a table: read once per request.
        $key = "supervised-people-{$user->id}";
        $known = request()->attributes;

        if (! $known->has($key)) {
            $teams = Team::query()->whereIn('supervisor_employee_id', $user->employeeIds())->with('members:id')->get();

            $known->set($key, $teams->isEmpty() ? [] : Employee::personIdsOf($teams
                ->flatMap(fn (Team $team): array => [...$team->members->modelKeys(), $team->supervisor_employee_id])
                ->unique()->values()->all()));
        }

        return $known->get($key);
    }

    public static function canViewAny(): bool
    {
        return parent::canViewAny() || static::supervisedPersonIds() !== [];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return static::seesEverybody() ? $query : $query->where(fn (Builder $q) => $q
            ->whereKey(static::supervisedPersonIds())
            ->when(parent::canViewAny(), fn (Builder $own) => $own->orWhere('created_by', auth()->id())));
    }

    /**
     * The page opens only for records of the list, so a link is offered
     * only for those.
     */
    public static function canView(Model $record): bool
    {
        return in_array((int) $record->getKey(), static::supervisedPersonIds(), true)
            || (parent::canView($record) && (static::seesEverybody() || (int) $record->created_by === (int) auth()->id()));
    }

    /**
     * A person's page, or null when this user may not open it.
     */
    public static function personUrl(?Employee $employee): ?string
    {
        return $employee !== null && static::canView($employee) ? static::getUrl('view', ['record' => $employee]) : null;
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\TeamTicketsRelationManager::class,
            RelationManagers\TeamMembershipsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        // Read-only resource: employee records come from LDAP, never edited
        // in-app. canEdit/canDelete already return false; dropping the
        // create/edit routes also prevents typed-URL access to a blank
        // form that would persist a half-empty record.
        return [
            'index' => Pages\ListEmployees::route('/'),
            'view' => Pages\ViewEmployee::route('/{record}'),
        ];
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }
}

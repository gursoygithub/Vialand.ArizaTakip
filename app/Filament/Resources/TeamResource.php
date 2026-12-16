<?php

namespace App\Filament\Resources;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Filament\Resources\TeamResource\Pages;
use App\Filament\Resources\TeamResource\RelationManagers;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\OrgUnitService;
use App\Support\CompanyEmail;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class TeamResource extends Resource
{
    protected static ?string $model = Team::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('ui.team');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ui.teams');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.request_settings');
    }

    /**
     * "Ad Soyad (Şirket)" — teams mix people from several companies, so the
     * company is shown next to every name.
     */
    public static function employeeLabel(Employee $employee): string
    {
        $company = $employee->company?->name ?? $employee->company_name;
        $label = $company ? "{$employee->name} ({$company})" : $employee->name;

        if ($employee->status === ActiveStatusEnum::INACTIVE) {
            return $label.' ⚠ '.__('ui.employee_inactive_short');
        }

        return CompanyEmail::isCorporate($employee->email) ? $label : $label.' ⚠ '.__('ui.no_company_email');
    }

    /**
     * Default rows for the SLA repeater: one per priority, pre-filled with
     * targets the admin can adjust.
     *
     * @return array<int, array{priority: int, response_minutes: int, resolution_minutes: int, success_threshold: int}>
     */
    public static function defaultSlaRows(): array
    {
        return collect(TaskPriorityEnum::cases())
            ->map(fn (TaskPriorityEnum $priority): array => [
                'priority' => $priority->value,
                'response_minutes' => Team::DEFAULT_SLA_MINUTES[$priority->value][0],
                'resolution_minutes' => Team::DEFAULT_SLA_MINUTES[$priority->value][1],
                'success_threshold' => 80,
            ])
            ->all();
    }

    /**
     * Pickers offer each active person once (their newest active HR
     * record); people already on the team stay listed (marked "pasif") so a
     * leaver is visible and can be removed.
     *
     * @param  array<int, int>  $keep
     */
    private static function activeEmployees(Builder $query, array $keep = []): Builder
    {
        return $query->with('company')->where(fn (Builder $q) => $q
            ->where(fn (Builder $active) => $active->where('status', ActiveStatusEnum::ACTIVE)->onePerPerson())
            ->when($keep !== [], fn (Builder $w) => $w->orWhereIn('employees.id', $keep)));
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make(__('ui.team_information'))
                    ->icon('heroicon-o-user-group')
                    ->columns(2)
                    ->schema([
                        Forms\Components\Select::make('ticket_type_id')
                            ->label(__('ui.ticket_type'))
                            ->relationship(
                                'ticketType',
                                'name',
                                fn (Builder $query) => $query->where('is_active', true)->orderBy('sort_order'),
                            )
                            ->required()
                            ->preload()
                            ->native(false)
                            ->validationMessages(['required' => __('ui.required')]),

                        Forms\Components\TextInput::make('name')
                            ->label(__('ui.name'))
                            ->required()
                            ->maxLength(100)
                            ->validationMessages(['required' => __('ui.required')]),

                        Forms\Components\Select::make('supervisor_employee_id')
                            ->label(__('ui.supervisor'))
                            ->relationship(
                                'supervisor',
                                'name',
                                fn (Builder $query, ?Team $record) => self::activeEmployees($query, array_filter([$record?->supervisor_employee_id])),
                            )
                            ->getOptionLabelFromRecordUsing(fn (Employee $record): string => self::employeeLabel($record))
                            ->searchable(['name', 'email'])
                            ->required()
                            ->live()
                            ->hint(fn (mixed $state): ?string => self::chosenPeopleProblem($state))
                            ->hintColor('danger')
                            ->hintIcon(fn (mixed $state): ?string => self::chosenPeopleProblem($state) ? 'heroicon-m-exclamation-triangle' : null)
                            ->validationMessages(['required' => __('ui.required')]),

                        Forms\Components\Select::make('work_calendar_id')
                            ->label(__('ui.work_calendar'))
                            ->relationship(
                                'workCalendar',
                                'name',
                                fn (Builder $query) => $query->where('is_active', true),
                            )
                            ->placeholder(__('ui.work_calendar_none'))
                            ->preload()
                            ->native(false),

                        Forms\Components\Select::make('members')
                            ->label(__('ui.team_members'))
                            ->relationship(
                                'members',
                                'name',
                                fn (Builder $query, ?Team $record) => self::activeEmployees($query, $record?->members()->pluck('employees.id')->all() ?? []),
                            )
                            ->getOptionLabelFromRecordUsing(fn (Employee $record): string => self::employeeLabel($record))
                            ->multiple()
                            ->searchable(['name', 'email'])
                            // Only people added by hand: the rest follow the HR units below.
                            ->loadStateFromRelationshipsUsing(fn (Forms\Components\Select $component, ?Team $record) => $component->state(
                                $record?->members()->wherePivotIn('source', [Team::MEMBER_MANUAL, Team::MEMBER_BOTH])->pluck('employees.id')->map(fn ($id): string => (string) $id)->all() ?? [],
                            ))
                            ->saveRelationshipsUsing(fn (Team $record, ?array $state) => self::saveManualMembers($record, $state ?? []))
                            ->helperText(fn (): ?string => OrgUnit::query()->exists() ? __('ui.team_members_manual_help') : null)
                            ->live()
                            ->hint(fn (mixed $state): ?string => self::chosenPeopleProblem($state))
                            ->hintColor('danger')
                            ->hintIcon(fn (mixed $state): ?string => self::chosenPeopleProblem($state) ? 'heroicon-m-exclamation-triangle' : null)
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('description')
                            ->label(__('ui.description'))
                            ->rows(2)
                            ->maxLength(500)
                            ->columnSpanFull(),

                        Forms\Components\Toggle::make('allow_self_assign')
                            ->label(__('ui.allow_self_assign'))
                            ->default(true)
                            ->inline(false),

                        Forms\Components\TextInput::make('hold_alert_minutes')
                            ->label(__('ui.hold_alert_hours'))
                            ->helperText(__('ui.hold_alert_hours_help'))
                            ->numeric()
                            ->minValue(0)
                            ->step(0.5)
                            ->suffix(__('ui.hours_short'))
                            ->default(8)
                            ->required()
                            ->formatStateUsing(fn ($state): float|int => $state === null ? 8 : $state / 60)
                            ->dehydrateStateUsing(fn ($state): int => (int) round(((float) $state) * 60)),

                        Forms\Components\Toggle::make('is_active')
                            ->label(__('ui.active'))
                            ->default(true)
                            ->inline(false)
                            // A switched-off team takes no new requests; the unfinished
                            // ones would be left with nobody to see them through.
                            ->rule(fn (?Team $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                $unfinished = $record && ! $value ? $record->tickets()->whereIn('status', Ticket::unfinishedStatuses())->count() : 0;

                                if ($unfinished > 0) {
                                    $fail(__('ui.team_has_unfinished_requests', ['count' => $unfinished]));
                                }
                            }),
                    ]),

                Forms\Components\Section::make(__('ui.team_units'))
                    ->description(__('ui.team_units_help'))
                    ->icon('heroicon-o-building-library')
                    ->visible(fn (): bool => OrgUnit::query()->exists())
                    ->schema([
                        Forms\Components\Select::make('units')
                            ->hiddenLabel()
                            ->placeholder(__('ui.team_units_placeholder'))
                            ->relationship('units', 'name')
                            ->options(fn (?Team $record): array => app(OrgUnitService::class)->options($record?->units()->pluck('org_units.id')->all() ?? []))
                            ->getOptionLabelsUsing(fn (array $values): array => array_intersect_key(
                                app(OrgUnitService::class)->options(array_map('intval', $values)),
                                array_flip($values),
                            ))
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->live(),

                        Forms\Components\Toggle::make('include_sub_units')
                            ->label(__('ui.team_units_sub'))
                            ->helperText(__('ui.team_units_sub_help'))
                            ->live(),

                        Forms\Components\Placeholder::make('units_preview')
                            ->label(__('ui.team_units_preview'))
                            ->visible(fn (Get $get): bool => filled($get('units')))
                            ->content(fn (Get $get): HtmlString => self::unitsPreview($get('units') ?? [], (bool) $get('include_sub_units'))),

                        Forms\Components\Actions::make([
                            Forms\Components\Actions\Action::make('useUnitManager')
                                ->label(fn (Get $get): string => __('ui.team_units_use_manager', ['name' => app(OrgUnitService::class)->managersOf($get('units') ?? [])->first()?->name ?? '']))
                                ->icon('heroicon-m-user')
                                ->color('gray')
                                ->visible(fn (Get $get, string $operation): bool => $operation !== 'view'
                                    && ($manager = app(OrgUnitService::class)->managersOf($get('units') ?? [])->first()) !== null
                                    && (int) $get('supervisor_employee_id') !== (int) $manager->id)
                                ->action(fn (Get $get, Set $set) => $set('supervisor_employee_id', app(OrgUnitService::class)->managersOf($get('units') ?? [])->first()?->id)),
                        ]),
                    ]),

                Forms\Components\Section::make(__('ui.sla_targets'))
                    ->description(__('ui.sla_targets_help'))
                    ->icon('heroicon-o-clock')
                    ->schema([
                        Forms\Components\Repeater::make('slaPolicies')
                            ->hiddenLabel()
                            ->relationship()
                            ->default(self::defaultSlaRows())
                            ->minItems(count(TaskPriorityEnum::cases()))
                            ->maxItems(count(TaskPriorityEnum::cases()))
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->columns(4)
                            ->schema([
                                Forms\Components\Select::make('priority')
                                    ->label(__('ui.priority'))
                                    ->options(TaskPriorityEnum::class)
                                    ->disabled()
                                    ->dehydrated()
                                    ->required(),

                                Forms\Components\TextInput::make('response_minutes')
                                    ->label(__('ui.response_minutes'))
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->required(),

                                Forms\Components\TextInput::make('resolution_minutes')
                                    ->label(__('ui.resolution_minutes'))
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->gte('response_minutes')
                                    ->validationMessages(['gte' => __('ui.resolution_must_exceed_response')])
                                    ->required(),

                                Forms\Components\TextInput::make('success_threshold')
                                    ->label(__('ui.success_threshold'))
                                    ->helperText(__('ui.success_threshold_help'))
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->suffix('%')
                                    ->default(80)
                                    ->required(),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['ticketType', 'supervisor.company', 'workCalendar', 'members:id,name,email,status'])
                ->withCount('members'))
            ->defaultSort('name')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('ui.name'))
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('ticketType.name')
                    ->label(__('ui.ticket_type'))
                    ->badge()
                    ->sortable(),

                Tables\Columns\TextColumn::make('supervisor.name')
                    ->label(__('ui.supervisor'))
                    ->description(fn (Team $record): ?string => $record->supervisor?->company?->name)
                    ->searchable(),

                Tables\Columns\TextColumn::make('members_count')
                    ->label(__('ui.members_count'))
                    ->badge()
                    ->color(fn (Team $record): string => self::peopleWithoutEmail($record) > 0 ? 'danger' : 'primary')
                    ->icon(fn (Team $record): ?string => self::peopleWithoutEmail($record) > 0 ? 'heroicon-m-exclamation-triangle' : null)
                    ->tooltip(fn (Team $record): ?string => self::peopleProblem(self::teamPeople($record)))
                    ->sortable(),

                Tables\Columns\TextColumn::make('workCalendar.name')
                    ->label(__('ui.work_calendar'))
                    ->placeholder(__('ui.work_calendar_none')),

                Tables\Columns\IconColumn::make('is_active')
                    ->label(__('ui.active'))
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('ticket_type_id')
                    ->label(__('ui.ticket_type'))
                    ->relationship('ticketType', 'name')
                    ->preload(),
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label(__('ui.active')),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make(),
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\DeleteAction::make(),
                ]),
            ]);
    }

    /**
     * People picked by hand; the sync that follows marks those who are also
     * in a linked unit.
     *
     * @param  array<int, int|string>  $employeeIds
     */
    private static function saveManualMembers(Team $team, array $employeeIds): void
    {
        $ids = array_map('intval', $employeeIds);

        DB::table('team_members')->where('team_id', $team->id)->whereIn('source', [Team::MEMBER_MANUAL, Team::MEMBER_BOTH])->whereNotIn('employee_id', $ids)->delete();
        $team->members()->syncWithoutDetaching(array_fill_keys($ids, ['source' => Team::MEMBER_MANUAL]));
    }

    /**
     * Who the chosen units would bring in, before anything is saved.
     *
     * @param  array<int, int|string>  $unitIds
     */
    private static function unitsPreview(array $unitIds, bool $withSubUnits): HtmlString
    {
        $service = app(OrgUnitService::class);
        $people = $service->peopleIn($service->nodes($unitIds, $withSubUnits));
        $managers = $service->managersOf($unitIds);
        $noEmail = $people->reject(fn (Employee $employee): bool => CompanyEmail::isCorporate($employee->email))->count();

        $lines = array_filter([
            '<strong>'.e(__('ui.team_units_people', ['count' => $people->count()])).'</strong>',
            e($people->take(40)->pluck('name')->implode(', ').($people->count() > 40 ? '… (+'.($people->count() - 40).')' : '')),
            $noEmail > 0 ? e(__('ui.team_units_no_email', ['count' => $noEmail])) : null,
            e($managers->isEmpty() ? __('ui.team_units_no_manager') : __('ui.team_units_manager', ['names' => $managers->pluck('name')->implode(', ')])),
        ]);

        return new HtmlString(implode('<br>', $lines));
    }

    /**
     * Supervisor plus members without a company e-mail address.
     */
    private static function peopleWithoutEmail(Team $team): int
    {
        return self::teamPeople($team)
            ->filter(fn (Employee $employee): bool => $employee->status === ActiveStatusEnum::INACTIVE || ! CompanyEmail::isCorporate($employee->email))
            ->count();
    }

    /**
     * @return Collection<int, Employee>
     */
    private static function teamPeople(Team $team): Collection
    {
        return collect([$team->supervisor])->filter()->merge($team->members);
    }

    /**
     * The warning for whoever is picked right now, so it shows while
     * choosing, not only after saving.
     */
    private static function chosenPeopleProblem(mixed $state): ?string
    {
        $ids = array_filter(array_map('intval', (array) $state));

        return $ids === [] ? null : self::peopleProblem(Employee::query()->whereKey($ids)->get(['id', 'name', 'email', 'status']));
    }

    /**
     * One line naming who has left HR ("pasif") and who has no company
     * e-mail, or null when everyone is fine.
     *
     * @param  Collection<int, Employee>  $people
     */
    private static function peopleProblem(Collection $people): ?string
    {
        $inactive = $people->filter(fn (Employee $employee): bool => $employee->status === ActiveStatusEnum::INACTIVE)->pluck('name');
        $noEmail = $people->reject(fn (Employee $employee): bool => $employee->status === ActiveStatusEnum::INACTIVE || CompanyEmail::isCorporate($employee->email))->pluck('name');

        return collect([
            $inactive->isNotEmpty() ? __('ui.team_people_inactive_named', ['names' => $inactive->implode(', ')]) : null,
            $noEmail->isNotEmpty() ? __('ui.team_people_without_email_named', ['names' => $noEmail->implode(', ')]) : null,
        ])->filter()->implode(' · ') ?: null;
    }

    /**
     * A team that already received tickets is deactivated, never deleted,
     * so its history stays intact for performance reports.
     */
    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record) && ! $record->tickets()->exists();
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\MembersTodayRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTeams::route('/'),
            'create' => Pages\CreateTeam::route('/create'),
            'view' => Pages\ViewTeam::route('/{record}'),
            'edit' => Pages\EditTeam::route('/{record}/edit'),
        ];
    }
}

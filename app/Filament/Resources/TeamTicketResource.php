<?php

namespace App\Filament\Resources;

use App\Enums\ActiveStatusEnum;
use App\Enums\FormFieldTypeEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\TaskStatusEnum;
use App\Filament\Resources\TeamTicketResource\Pages;
use App\Models\Employee;
use App\Models\SubArea;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketTopic;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Services\ApprovalService;
use App\Services\TicketViews;
use App\Services\TicketWorkflowService;
use App\Services\WorkCalendarService;
use App\Services\WorkingTimeCalculator;
use App\Support\AreaOptions;
use App\Support\CompanyEmail;
use App\Support\RichText;
use App\Support\SlaSummary;
use App\Support\TeamClock;
use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * "Talepler": requests of the type/team model. Rows left from the old
 * system (no team) are never shown.
 *
 * Access follows this resource's own Shield permissions (Roller →
 * "Talepler": view_any / view / create_team::ticket). Everything else a
 * person may do on a request comes from their place in the team, not from
 * the role.
 */
class TeamTicketResource extends Resource implements HasShieldPermissions
{
    protected static ?string $model = Ticket::class;

    protected static ?string $slug = 'requests';

    protected static ?string $navigationIcon = 'heroicon-o-inbox-stack';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'ticket_no';

    /**
     * @return array<int, string>
     */
    public static function getPermissionPrefixes(): array
    {
        return ['view', 'view_any', 'create'];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('view_any_team::ticket') ?? false;
    }

    public static function canView(Model $record): bool
    {
        return auth()->user()?->can('view_team::ticket') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->can('create_team::ticket') ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('ui.request');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ui.requests');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.requests');
    }

    public static function getNavigationBadge(): ?string
    {
        $employeeIds = auth()->user()?->employeeIds() ?? [];

        if ($employeeIds === []) {
            return null;
        }

        $count = static::getEloquentQuery()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('status', [TaskStatusEnum::ASSIGNED, TaskStatusEnum::IN_PROGRESS])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleInTeamWorkflow(auth()->user());
    }

    // ── Create form ─────────────────────────────────────────────────────

    public static function form(Form $form): Form
    {
        return $form
            ->columns(['default' => 1, 'lg' => 3])
            ->schema([
                Forms\Components\Placeholder::make('own_email_warning')
                    ->hiddenLabel()
                    ->content(fn (): ?HtmlString => CompanyEmail::ownWarning(auth()->user()))
                    ->visible(fn (): bool => CompanyEmail::ownWarning(auth()->user()) !== null)
                    ->columnSpanFull(),

                Forms\Components\Group::make(self::createSections())
                    ->columnSpan(['default' => 1, 'lg' => 2]),

                // What the request will be, built up while the form is filled.
                Forms\Components\Group::make([
                    Forms\Components\Section::make(__('ui.request_summary'))
                        ->icon('heroicon-o-clipboard-document-check')
                        ->schema([
                            Forms\Components\Placeholder::make('request_summary')
                                ->hiddenLabel()
                                ->content(fn (Get $get, Component $livewire): HtmlString => self::createSummary($get, $livewire)),
                        ]),
                ])
                    ->columnSpan(1)
                    ->extraAttributes(['style' => 'position:sticky;top:5.5rem;align-self:start;']),
            ]);
    }

    /**
     * The steps of the create form, numbered in the order they are filled.
     *
     * @return array<int, Forms\Components\Component>
     */
    private static function createSections(): array
    {
        return [
            Forms\Components\Section::make('1 · '.__('ui.request_type_step'))
                ->icon('heroicon-o-rectangle-stack')
                ->schema([
                    Forms\Components\ToggleButtons::make('ticket_type_id')
                        ->hiddenLabel()
                        ->options(fn (): array => TicketType::active()->ordered()->pluck('name', 'id')->all())
                        ->icons(fn (): array => TicketType::active()->pluck('icon', 'id')->filter()->all())
                        ->colors(fn (): array => TicketType::active()->pluck('color', 'id')->filter()->all())
                        ->inline()
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, mixed $state): void {
                            $set('team_id', null);
                            $set('custom_fields', self::blankCustomFields($state));
                            $set('area_id', null);
                            $set('sub_area_id', null);
                        })
                        ->validationMessages(['required' => __('ui.request_type_required')]),
                ]),

            Forms\Components\Section::make('2 · '.__('ui.request_team_step'))
                ->icon('heroicon-o-user-group')
                ->columns(2)
                ->visible(fn (Get $get): bool => filled($get('ticket_type_id')))
                ->schema([
                    Forms\Components\Select::make('team_id')
                        ->label(__('ui.team'))
                        ->options(fn (Get $get): array => Team::query()
                            ->active()
                            ->where('ticket_type_id', $get('ticket_type_id'))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->helperText(fn (Get $get): ?string => self::teamHint($get('team_id')))
                        ->required()
                        ->live()
                        ->native(false)
                        ->validationMessages(['required' => __('ui.request_team_required')]),

                    Forms\Components\ToggleButtons::make('priority')
                        ->label(__('ui.priority'))
                        ->options(TaskPriorityEnum::class)
                        ->default(TaskPriorityEnum::Medium->value)
                        ->grouped()
                        ->live()
                        ->required(),

                ]),

            Forms\Components\Section::make(fn (Get $get): string => '3 · '.__('ui.location'))
                ->icon('heroicon-o-map-pin')
                ->columns(2)
                ->visible(fn (Get $get): bool => self::locationRequirement($get('ticket_type_id')) !== LocationRequirementEnum::Hidden
                    && filled($get('ticket_type_id')))
                ->schema([
                    Forms\Components\Select::make('area_id')
                        ->label(__('ui.area'))
                        ->options(fn (): array => AreaOptions::grouped(auth()->user()?->employee?->company_id))
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('sub_area_id', null))
                        ->required(fn (Get $get): bool => self::locationRequirement($get('ticket_type_id')) === LocationRequirementEnum::Required),

                    Forms\Components\Select::make('sub_area_id')
                        ->label(__('ui.sub_area'))
                        ->options(fn (Get $get): array => $get('area_id')
                            ? SubArea::where('area_id', $get('area_id'))->orderBy('name')->pluck('name', 'id')->all()
                            : [])
                        ->searchable()
                        ->required(fn (Get $get): bool => self::locationRequirement($get('ticket_type_id')) === LocationRequirementEnum::Required),
                ]),

            Forms\Components\Section::make(fn (Get $get): string => (self::locationRequirement($get('ticket_type_id')) === LocationRequirementEnum::Hidden ? '3' : '4').' · '.__('ui.request_details_step'))
                ->icon('heroicon-o-document-text')
                ->visible(fn (Get $get): bool => filled($get('ticket_type_id')))
                ->schema([
                    // Every request has a subject: the title in lists, on its page and in mails.
                    Forms\Components\TextInput::make('title')
                        ->label(__('ui.request_title'))
                        ->helperText(__('ui.request_title_help'))
                        ->required()
                        ->maxLength(150)
                        ->columnSpanFull(),

                    Forms\Components\Group::make()
                        ->statePath('custom_fields')
                        ->columns(['default' => 1, 'md' => 6])
                        ->schema(fn (Get $get): array => self::customFieldComponents($get('ticket_type_id'))),

                    // No attachFiles: the editor would put files on a public
                    // URL; they belong in the attachments field below.
                    Forms\Components\RichEditor::make('description')
                        ->label(__('ui.description'))
                        ->helperText(__('ui.request_description_help'))
                        ->toolbarButtons(['bold', 'italic', 'underline', 'strike', 'link', 'bulletList', 'orderedList', 'h3', 'blockquote', 'undo', 'redo'])
                        ->required()
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (mb_strlen(RichText::plain($value)) < 10) {
                                $fail(__('ui.request_description_short'));
                            } elseif (strlen((string) $value) > 50000) {
                                $fail(__('ui.request_description_long'));
                            }
                        }),

                    Forms\Components\Select::make('watchers')
                        ->label(__('ui.watchers'))
                        ->helperText(__('ui.watchers_help'))
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => self::watcherCandidates()
                            ->where(fn (Builder $query) => $query->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                            ->limit(30)
                            ->get()
                            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])
                            ->all())
                        ->getOptionLabelsUsing(fn (array $values): array => Employee::with('company')->whereKey($values)->get()
                            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])
                            ->all())
                        ->required(fn (Get $get, Component $livewire): bool => ! ($get('notify_manager') && self::requesterManagers($livewire)['reachable']->isNotEmpty())
                            && (bool) TicketType::find($get('ticket_type_id'))?->requiresWatchers((array) $get('custom_fields')))
                        ->validationMessages(['required' => __('ui.workflow_watchers_required')])
                        ->live()
                        ->columnSpanFull(),

                    Forms\Components\Checkbox::make('notify_manager')
                        ->label(__('ui.notify_manager'))
                        ->helperText(fn (Component $livewire): string => self::notifyManagerHint(self::requesterManagers($livewire)))
                        ->visible(fn (Component $livewire): bool => self::requesterManagers($livewire)['reachable']->isNotEmpty())
                        ->live()
                        ->columnSpanFull(),

                    // The rule's approval, or the one the requester may ask for.
                    Forms\Components\Checkbox::make('request_approval')
                        ->label(__('ui.request_approval'))
                        ->helperText(__('ui.request_approval_help'))
                        ->visible(fn (Get $get): bool => filled($get('team_id')) && self::approvalLevels($get) === 0)
                        ->live()
                        ->columnSpanFull(),

                    Forms\Components\Placeholder::make('approval_preview')
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => filled($get('team_id')) && self::approvalLevels($get, (bool) $get('request_approval')) > 0)
                        ->content(fn (Get $get): HtmlString => self::approvalPreview(self::approvalLevels($get, (bool) $get('request_approval'))))
                        ->columnSpanFull(),

                    Forms\Components\SpatieMediaLibraryFileUpload::make('task_attachments')
                        ->label(__('ui.images'))
                        ->collection('task_attachments')
                        ->multiple()
                        ->maxFiles(5)
                        ->maxSize(10240)
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                        ->panelLayout('grid')
                        ->imagePreviewHeight('140')
                        ->openable()
                        ->helperText(__('ui.attachments_help'))
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * The live card beside the create form: type, team and its supervisor,
     * priority, SLA targets, approval and who will be informed.
     */
    public static function createSummary(Get $get, Component $livewire): HtmlString
    {
        $type = filled($get('ticket_type_id')) ? TicketType::find($get('ticket_type_id')) : null;
        $team = filled($get('team_id')) ? Team::query()->with(['supervisor', 'slaPolicies', 'workCalendar'])->find($get('team_id')) : null;
        $priorityState = $get('priority');
        $priority = $priorityState instanceof TaskPriorityEnum ? $priorityState : TaskPriorityEnum::tryFrom((int) $priorityState);
        $policy = $team && $priority ? $team->slaPolicyFor($priority) : null;
        $levels = $team ? self::approvalLevels($get, (bool) $get('request_approval')) : 0;
        $informed = count((array) $get('watchers'))
            + ($get('notify_manager') ? self::requesterManagers($livewire)['reachable']->count() : 0);

        return new HtmlString(view('filament.partials.request-create-summary', [
            'type' => $type,
            'team' => $team,
            'priority' => $priority,
            'policy' => $policy ? [
                'response' => self::targetDuration($policy->response_minutes, $team->clock()),
                'resolution' => self::targetDuration($policy->resolution_minutes, $team->clock()),
                'clock' => self::clockLabel($team->clock()),
            ] : null,
            'levels' => $levels,
            'informed' => $informed,
        ])->render());
    }

    /**
     * Inputs for the selected type's own fields (stored in custom_fields).
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function customFieldComponents(mixed $ticketTypeId): array
    {
        if (blank($ticketTypeId)) {
            return [];
        }

        $fields = TicketType::find($ticketTypeId)?->form_fields ?? [];

        // One field fills the row, two share it, four make two rows of two,
        // otherwise three a row. Long texts always take the whole row.
        $short = collect($fields)->reject(fn (array $field): bool => ($field['type'] ?? null) === FormFieldTypeEnum::Textarea->value)->count();
        $span = match (true) {
            $short <= 1 => 6,
            $short === 2, $short === 4 => 3,
            default => 2,
        };

        return collect($fields)
            ->map(function (array $field) use ($span): ?Forms\Components\Component {
                $type = FormFieldTypeEnum::tryFrom($field['type'] ?? '');

                $component = match ($type) {
                    FormFieldTypeEnum::Text => Forms\Components\TextInput::make($field['key'])->maxLength(255),
                    FormFieldTypeEnum::Textarea => Forms\Components\Textarea::make($field['key'])->rows(3)->columnSpanFull(),
                    FormFieldTypeEnum::Number => Forms\Components\TextInput::make($field['key'])->numeric(),
                    FormFieldTypeEnum::Select => Forms\Components\Select::make($field['key'])
                        ->options(collect($field['options'] ?? [])->mapWithKeys(fn ($option): array => [$option => $option])->all())
                        ->live(condition: filled($field['cc_required_options'] ?? null) || filled($field['approval_options_0'] ?? null)
                            || filled($field['approval_options_1'] ?? null) || filled($field['approval_options_2'] ?? null))
                        ->native(false),
                    FormFieldTypeEnum::Date => Forms\Components\DatePicker::make($field['key']),
                    FormFieldTypeEnum::Checkbox => Forms\Components\Toggle::make($field['key'])->inline(false),
                    default => null,
                };

                return $component
                    ?->columnSpan($type === FormFieldTypeEnum::Textarea ? 'full' : ['default' => 1, 'md' => $span])
                    ->label($field['label'])
                    ->required((bool) ($field['required'] ?? false) && $type !== FormFieldTypeEnum::Checkbox)
                    ->helperText($field['help'] ?? null);
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Empty state keyed by the type's field keys. A plain [] reaches the
     * browser as a JS array, which silently drops string keys like
     * "device_kind" on the next request, so required fields never arrive.
     *
     * @return array<string, mixed>
     */
    public static function blankCustomFields(mixed $ticketTypeId): array
    {
        $fields = blank($ticketTypeId) ? [] : (TicketType::find($ticketTypeId)?->form_fields ?? []);

        return collect($fields)
            ->filter(fn (array $field): bool => filled($field['key'] ?? null))
            ->mapWithKeys(fn (array $field): array => [
                $field['key'] => ($field['type'] ?? null) === FormFieldTypeEnum::Checkbox->value ? false : null,
            ])
            ->all();
    }

    /**
     * People who can be kept informed: active and reachable by e-mail,
     * never the requester themself.
     */
    /**
     * Approval levels the form's choices lead to.
     */
    public static function approvalLevels(Get $get, bool $requested = false): int
    {
        $team = Team::query()->with('ticketType')->find($get('team_id'));

        return $team === null ? 0 : app(ApprovalService::class)->levelsFor($team, (array) $get('custom_fields'), $requested);
    }

    /**
     * "Bu talep ekibe gitmeden önce onaya gider: …", from HR as it is now.
     */
    public static function approvalPreview(int $levels): HtmlString
    {
        $user = auth()->user();
        $lines = collect($user ? app(ApprovalService::class)->preview($user, $levels) : [])
            ->map(fn (array $level, int $no): string => '<strong>'.e(__('ui.approval_level_label', ['level' => $no])).':</strong> '
                .e($level['names'] === [] ? __('ui.approval_admins') : implode(', ', $level['names']))
                .($level['source'] === TicketApproval::SOURCE_HR ? '' : ' <span style="opacity:.7">('.e(__('ui.approval_source_'.$level['source'])).')</span>'))
            ->implode('<br>');

        return new HtmlString('<div style="border-left:3px solid #f59e0b;padding:6px 10px;border-radius:4px;background:rgba(245,158,11,.08)">'
            .e(__('ui.approval_preview_intro')).'<br>'.$lines.'</div>');
    }

    /**
     * The requester's HR managers, worked out once per request on the
     * create page.
     *
     * @return array{reachable: Collection<int, Employee>, unreachable: Collection<int, Employee>}
     */
    public static function requesterManagers(Component $livewire): array
    {
        return $livewire instanceof Pages\CreateTeamTicket
            ? $livewire->requesterManagers
            : ['reachable' => collect(), 'unreachable' => collect()];
    }

    /**
     * @param  array{reachable: Collection<int, Employee>, unreachable: Collection<int, Employee>}  $managers
     */
    public static function notifyManagerHint(array $managers): string
    {
        $hint = __('ui.notify_manager_help', ['names' => $managers['reachable']->pluck('name')->implode(', ')]);

        if ($managers['unreachable']->isNotEmpty()) {
            $hint .= ' '.__('ui.notify_manager_unreachable', ['names' => $managers['unreachable']->pluck('name')->implode(', ')]);
        }

        return $hint;
    }

    public static function watcherCandidates(): Builder
    {
        return Employee::query()
            ->with('company')
            ->where('status', ActiveStatusEnum::ACTIVE)
            ->where(fn (Builder $query) => CompanyEmail::domains() === []
                ? $query->whereRaw('1 = 0')
                : collect(CompanyEmail::domains())->each(fn (string $domain) => $query->orWhere('email', 'like', '%@'.$domain)))
            ->onePerPerson()
            ->when(auth()->user()?->employeeIds(), fn (Builder $query, array $ownIds) => $query->whereKeyNot($ownIds))
            ->orderBy('name');
    }

    /**
     * @return array<int, string>
     */
    public static function subAreaOptions(mixed $areaId): array
    {
        return $areaId ? SubArea::where('area_id', $areaId)->orderBy('name')->pluck('name', 'id')->all() : [];
    }

    public static function locationRequirement(mixed $ticketTypeId): LocationRequirementEnum
    {
        return TicketType::find($ticketTypeId)?->location_requirement ?? LocationRequirementEnum::Optional;
    }

    private static function teamHint(mixed $teamId): ?string
    {
        $team = $teamId ? Team::with(['supervisor.company', 'members.company'])->find($teamId) : null;

        if ($team === null) {
            return null;
        }

        // Known to be nobody at work now (HR's work calendar): the request is
        // still taken, the requester just knows when it will be seen.
        $calendar = app(WorkCalendarService::class);
        $statuses = $team->members->push($team->supervisor)->filter()
            ->map(fn (Employee $employee): ?string => $calendar->statusAt($employee));
        $nobodyAtWork = $statuses->isNotEmpty() && $statuses->every(fn (?string $status): bool => in_array($status, [WorkCalendarService::OFF, WorkCalendarService::LEAVE], true));

        return __('ui.request_team_hint', ['name' => TeamResource::employeeLabel($team->supervisor)])
            .($nobodyAtWork ? ' · '.__('ui.request_team_nobody_at_work') : '');
    }

    public static function humanMinutes(int $minutes): string
    {
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;

        return collect([
            $days ? $days.' '.__('ui.days') : null,
            $hours ? $hours.' '.__('ui.hours_short') : null,
            $rest ? $rest.' '.__('ui.minutes_short') : null,
        ])->filter()->implode(' ') ?: '0 '.__('ui.minutes_short');
    }

    // ── List ────────────────────────────────────────────────────────────

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => app(TicketViews::class)->withNoteCounts($query->with([
                'ticketType', 'team', 'employee', 'createdBy', 'currentCycle.workCalendar', 'area', 'subArea', 'topic', 'latestComment.changedBy',
            ]), auth()->user()))
            ->defaultSort('created_at', 'desc')
            ->poll('10s')
            ->columns([
                // The subject under the number, cut short; the whole of it on hover.
                Tables\Columns\TextColumn::make('ticket_no')
                    ->label(__('ui.ticket_no'))
                    ->weight('bold')
                    ->description(fn (Ticket $record): ?string => filled($record->title) ? Str::limit($record->title, 60) : null)
                    ->tooltip(fn (Ticket $record): ?string => filled($record->title) && mb_strlen($record->title) > 60 ? $record->title : null)
                    ->searchable(['ticket_no', 'title'])
                    ->copyable(),

                // Lit up while there is a note the viewer has not seen;
                // opens the request at its notes.
                Tables\Columns\ViewColumn::make('notes_count')
                    ->label(__('ui.list_notes'))
                    ->view('filament.tables.columns.request-notes')
                    // The first click ("asc") brings the latest note to the top.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => app(TicketViews::class)->sortByLatestNote($query, newestFirst: $direction === 'asc'))
                    ->url(fn (Ticket $record): string => $record->panelUrl($record->notes_count > 0 ? Ticket::SECTION_ACTIVITY : null))
                    ->toggleable(),

                Tables\Columns\TextColumn::make('ticketType.name')
                    ->label(__('ui.ticket_type'))
                    ->badge()
                    ->color(fn (Ticket $record): string => $record->ticketType?->color ?: 'gray')
                    ->icon(fn (Ticket $record): ?string => $record->ticketType?->icon)
                    ->toggleable(),

                Tables\Columns\TextColumn::make('team.name')
                    ->label(__('ui.team'))
                    ->toggleable(),

                Tables\Columns\TextColumn::make('topic.name')
                    ->label(__('ui.team_topic'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('area.name')
                    ->label(__('ui.area'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('subArea.name')
                    ->label(__('ui.sub_area'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('priority')
                    ->label(__('ui.priority'))
                    ->badge()
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label(__('ui.status'))
                    ->badge()
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('employee.name')
                    ->label(__('ui.assigned_employee'))
                    ->placeholder(fn (Ticket $record): string => $record->isLive() ? __('ui.request_in_pool') : '—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('createdBy.name')
                    ->label(__('ui.requester'))
                    // The name HR has, as everywhere else on the request.
                    ->state(fn (Ticket $record): ?string => $record->createdBy?->employee?->name ?? $record->createdBy?->name)
                    ->toggleable(),

                Tables\Columns\TextColumn::make('sla_state')
                    ->label(__('ui.sla_indicator'))
                    ->state(fn (Ticket $record): string => self::slaLabel($record))
                    ->color(fn (Ticket $record): string => self::slaColor($record))
                    ->icon('heroicon-o-clock')
                    ->badge()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('ui.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('ticket_type_id')
                    ->label(__('ui.ticket_type'))
                    ->relationship('ticketType', 'name')
                    ->multiple()
                    ->preload(),
                Tables\Filters\SelectFilter::make('team_id')
                    ->label(__('ui.team'))
                    ->relationship('team', 'name')
                    ->multiple()
                    ->preload(),
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('ui.status'))
                    ->multiple()
                    ->options(collect(Pages\ListTeamTickets::STATUSES)
                        ->mapWithKeys(fn (TaskStatusEnum $status): array => [$status->value => $status->getLabel()])
                        ->all()),
                Tables\Filters\SelectFilter::make('priority')
                    ->label(__('ui.priority'))
                    ->multiple()
                    ->options(TaskPriorityEnum::class),
                // One entry per person; matches all their HR records. Only
                // people on requests the viewer may see are offered.
                Tables\Filters\SelectFilter::make('assignee')
                    ->label(__('ui.assigned_employee'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => Employee::query()
                        ->whereIn('id', static::getEloquentQuery()->whereNotNull('employee_id')->select('employee_id'))
                        ->orderByDesc('id')
                        ->get(['id', 'name', 'tc_no'])
                        ->unique(fn (Employee $employee): string => filled($employee->tc_no) ? $employee->tc_no : 'id:'.$employee->id)
                        ->sortBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['values'] ?? [], fn (Builder $q, array $ids) => $q
                        ->whereIn('employee_id', Employee::query()->whereKey($ids)->get()->flatMap(fn (Employee $employee): array => $employee->personIds())))),
                Tables\Filters\SelectFilter::make('topic_id')
                    ->label(__('ui.team_topic'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => TicketTopic::withTrashed()->with('ticketType')
                        ->whereIn('id', static::getEloquentQuery()->whereNotNull('topic_id')->select('topic_id'))
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (TicketTopic $topic): array => [$topic->id => $topic->name.' ('.$topic->ticketType?->name.')'])
                        ->all()),
                Tables\Filters\SelectFilter::make('created_by')
                    ->label(__('ui.requester'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => User::query()
                        ->whereIn('id', static::getEloquentQuery()->select('created_by'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                Tables\Filters\SelectFilter::make('area_id')
                    ->label(__('ui.area'))
                    ->multiple()
                    ->options(fn (): array => AreaOptions::grouped()),
                Tables\Filters\TernaryFilter::make('sla_breached')
                    ->label(__('ui.filter_sla_breached'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->slaBreached(),
                        false: fn (Builder $query): Builder => $query->slaBreached(false),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                Tables\Filters\Filter::make('new_notes')
                    ->label(__('ui.filter_new_notes'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => app(TicketViews::class)->withNewNotes($query, auth()->user())),
                Tables\Filters\Filter::make('created_between')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label(__('ui.filter_created_from')),
                        Forms\Components\DatePicker::make('until')->label(__('ui.filter_created_until')),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        filled($data['from'] ?? null) ? __('ui.filter_created_from').': '.Carbon::parse($data['from'])->format('d.m.Y') : null,
                        filled($data['until'] ?? null) ? __('ui.filter_created_until').': '.Carbon::parse($data['until'])->format('d.m.Y') : null,
                    ])),
            ])
            ->filtersFormColumns(2)
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->emptyStateHeading(__('ui.request_empty_heading'))
            ->emptyStateDescription(__('ui.request_empty_description'))
            ->emptyStateIcon('heroicon-o-inbox');
    }

    /**
     * Short SLA state for the list: remaining time, paused, or the outcome.
     */
    public static function slaLabel(Ticket $ticket): string
    {
        $cycle = $ticket->currentCycle;

        if (! $cycle) {
            return '—';
        }

        // Resolved or closed: the result, not a paused clock.
        if (in_array($ticket->status, [TaskStatusEnum::RESOLVED, TaskStatusEnum::CLOSED], true)) {
            return (string) SlaSummary::for($ticket)->label();
        }

        if ($cycle->outcome !== null) {
            return $cycle->outcome->getLabel();
        }

        if ($cycle->isPaused()) {
            return __('ui.sla_paused');
        }

        return self::remainingLabel(app(TicketWorkflowService::class)->remainingWorkingMinutes($cycle));
    }

    /**
     * "8 sa 15 dk kaldı" / "2 sa gecikti" — always in working time.
     */
    /**
     * What a team's SLA time runs on, in words.
     */
    public static function clockLabel(WorkCalendar|TeamClock|null $clock): string
    {
        return match (true) {
            $clock instanceof TeamClock => __('ui.clock_team_shifts'),
            $clock !== null => $clock->name,
            default => __('ui.around_the_clock'),
        };
    }

    public static function remainingLabel(int $remainingMinutes): string
    {
        return $remainingMinutes > 0
            ? __('ui.sla_due', ['time' => self::workingDuration($remainingMinutes)])
            : __('ui.sla_overdue', ['time' => self::workingDuration(abs($remainingMinutes))]);
    }

    /**
     * Working-time duration as hours and minutes only: "1 gün" would wrongly
     * suggest 24 hours of work.
     */
    public static function workingDuration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return collect([
            $hours ? $hours.' '.__('ui.hours_short') : null,
            $rest || ! $hours ? $rest.' '.__('ui.minutes_short') : null,
        ])->filter()->implode(' ');
    }

    /**
     * An SLA target or pause: days only where time runs around the clock.
     * 24 working hours are about three working days, not "1 gün".
     */
    public static function targetDuration(int $minutes, WorkCalendar|TeamClock|null $clock): string
    {
        return app(WorkingTimeCalculator::class)->isContinuous($clock)
            ? self::humanMinutes($minutes)
            : self::workingDuration($minutes);
    }

    public static function slaColor(Ticket $ticket): string
    {
        $cycle = $ticket->currentCycle;

        if (! $cycle) {
            return 'gray';
        }

        if (in_array($ticket->status, [TaskStatusEnum::RESOLVED, TaskStatusEnum::CLOSED], true)) {
            return SlaSummary::for($ticket)->tone();
        }

        if ($cycle->outcome !== null) {
            return $cycle->outcome->countsForPerformance()
                ? ($cycle->resolution_breached ? 'danger' : 'success')
                : 'gray';
        }

        if ($cycle->isPaused()) {
            return 'gray';
        }

        if ($cycle->resolution_breached || $cycle->resolution_due_at->isPast()) {
            return 'danger';
        }

        $workflow = app(TicketWorkflowService::class);

        return $workflow->elapsedRatio($cycle) >= $workflow->warningRatio()
            ? 'warning'
            : 'success';
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTeamTickets::route('/'),
            'create' => Pages\CreateTeamTicket::route('/create'),
            'view' => Pages\ViewTeamTicket::route('/{record}'),
        ];
    }
}

<?php

namespace App\Filament\Resources;

use App\Enums\ActiveStatusEnum;
use App\Filament\Resources\DelegationResource\Pages;
use App\Models\Delegation;
use App\Models\Employee;
use App\Services\DelegationService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * "Vekaletler": who acts for whom. Givers see what they gave, delegates what
 * they received, administrators and team managers everything. A delegation
 * is never edited: it is revoked and given again, so the record says what
 * held when.
 */
class DelegationResource extends Resource
{
    protected static ?string $model = Delegation::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('ui.delegation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ui.delegations');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.requests');
    }

    private static function service(): DelegationService
    {
        return app(DelegationService::class);
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        $employeeIds = $user->employeeIds();

        // Holding the permission shows the screen even with nothing to give
        // yet, so the person can read why.
        return $user->can(DelegationService::PERMISSION_GRANT)
            || self::service()->canManageAll($user)
            || ($employeeIds !== [] && Delegation::query()->where(fn (Builder $q) => $q
                ->whereIn('grantor_employee_id', $employeeIds)->orWhereIn('delegate_employee_id', $employeeIds))->exists());
    }

    public static function canCreate(): bool
    {
        return auth()->user() !== null && self::service()->canRecord(auth()->user());
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();
        $query = parent::getEloquentQuery()->with(['grantor.company', 'createdBy.employee', 'delegate.company', 'teams', 'revokedBy']);

        if ($user === null || self::service()->canManageAll($user)) {
            return $query;
        }

        $employeeIds = $user->employeeIds();

        return $employeeIds === []
            ? $query->whereRaw('1 = 0')
            : $query->where(fn (Builder $q) => $q->whereIn('grantor_employee_id', $employeeIds)->orWhereIn('delegate_employee_id', $employeeIds));
    }

    public static function form(Form $form): Form
    {
        $user = auth()->user();
        $service = self::service();
        $manager = $user !== null && $service->canManageAll($user);
        // Whose rights are lent: the user, or (for managers) anybody chosen.
        $grantor = fn (Get $get): ?Employee => filled($get('grantor_employee_id')) ? Employee::query()->find($get('grantor_employee_id')) : null;
        $requestRight = fn (Get $get): bool => array_intersect((array) $get('rights'), DelegationService::NOTIFIED_RIGHTS) !== [];
        $teamRight = fn (Get $get): bool => array_intersect((array) $get('rights'), DelegationService::TEAM_RIGHTS) !== [];

        return $form->columns(2)->schema([
            Forms\Components\Select::make('grantor_employee_id')
                ->label(__('ui.delegation_grantor'))
                ->helperText(__('ui.delegation_grantor_help'))
                ->options(fn (): array => $manager
                    ? $service->possibleGrantors()->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])->all()
                    : [])
                ->default($user !== null && $service->canGrant($user) ? $user->employee?->id : null)
                ->searchable()
                ->required()
                ->visible($manager)
                ->dehydratedWhenHidden()
                ->live()
                ->afterStateUpdated(function (Forms\Set $set): void {
                    $set('rights', []);
                    $set('team_ids', []);
                })
                ->columnSpanFull(),

            Forms\Components\Hidden::make('grantor_employee_id')
                ->default($user?->employee?->id)
                ->visible(! $manager),

            Forms\Components\Select::make('delegate_employee_id')
                ->label(__('ui.delegation_delegate'))
                ->helperText(__('ui.delegation_delegate_help'))
                ->searchable()
                ->getSearchResultsUsing(fn (string $search, Get $get): array => Employee::query()
                    ->with('company')
                    ->where('status', ActiveStatusEnum::ACTIVE)
                    ->onePerPerson()
                    ->whereKeyNot($grantor($get)?->personIds() ?: [0])
                    ->where('name', 'like', '%'.$search.'%')
                    ->orderBy('name')
                    ->limit(30)
                    ->get()
                    ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])
                    ->all())
                ->getOptionLabelUsing(fn ($value): ?string => ($employee = Employee::with('company')->find($value)) ? TeamResource::employeeLabel($employee) : null)
                ->required()
                ->columnSpanFull(),

            Forms\Components\CheckboxList::make('rights')
                ->label(__('ui.delegation_rights'))
                ->helperText(__('ui.delegation_rights_help'))
                ->options(fn (Get $get): array => array_intersect_key(DelegationService::rightLabels(), array_flip($service->grantableRights($grantor($get)))))
                ->required()
                ->live()
                ->columnSpanFull(),

            Forms\Components\CheckboxList::make('team_ids')
                ->label(__('ui.delegation_teams'))
                ->options(fn (Get $get): array => $service->grantableTeams($grantor($get))->pluck('name', 'id')->all())
                ->visible($teamRight)
                ->required($teamRight)
                ->columnSpanFull(),

            Forms\Components\Radio::make('notify_mode')
                ->label(__('ui.delegation_notify'))
                ->options(DelegationService::notifyLabels())
                ->helperText(__('ui.delegation_notify_help'))
                ->default(DelegationService::NOTIFY_GRANTOR)
                ->visible($requestRight)
                ->required($requestRight)
                ->columnSpanFull(),

            Forms\Components\DateTimePicker::make('starts_at')
                ->label(__('ui.delegation_starts_at'))
                ->default(now())
                ->seconds(false)
                ->required(),

            Forms\Components\DateTimePicker::make('ends_at')
                ->label(__('ui.delegation_ends_at'))
                ->helperText(__('ui.delegation_ends_at_help'))
                ->seconds(false)
                ->after('starts_at'),

            Forms\Components\Textarea::make('note')
                ->label(__('ui.delegation_note'))
                ->rows(2)
                ->maxLength(500)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('grantor.name')
                    ->label(__('ui.delegation_grantor'))
                    ->description(fn (Delegation $record): ?string => $record->created_by_user_id !== null
                        && ! in_array((int) $record->grantor_employee_id, $record->createdBy?->employeeIds() ?? [], true)
                        ? __('ui.delegation_recorded_by', ['name' => $record->createdBy?->employee?->name ?? $record->createdBy?->name])
                        : null),

                Tables\Columns\TextColumn::make('delegate.name')
                    ->label(__('ui.delegation_delegate'))
                    ->description(fn (Delegation $record): ?string => $record->delegate?->company?->name),

                Tables\Columns\TextColumn::make('rights')
                    ->label(__('ui.delegation_rights'))
                    ->state(fn (Delegation $record): array => collect($record->rights)->map(fn (string $right): string => DelegationService::rightLabels()[$right] ?? $right)->all())
                    ->badge()
                    ->color('gray'),

                Tables\Columns\TextColumn::make('teams.name')
                    ->label(__('ui.delegation_teams'))
                    ->listWithLineBreaks()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('notify_mode')
                    ->label(__('ui.delegation_notify'))
                    ->formatStateUsing(fn (string $state): string => DelegationService::notifyLabels()[$state] ?? $state)
                    ->wrap(),

                Tables\Columns\TextColumn::make('starts_at')
                    ->label(__('ui.delegation_starts_at'))
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                Tables\Columns\TextColumn::make('ends_at')
                    ->label(__('ui.delegation_ends_at'))
                    ->dateTime('d M Y H:i')
                    ->placeholder(__('ui.delegation_until_revoked')),

                Tables\Columns\TextColumn::make('state')
                    ->label(__('ui.status'))
                    ->state(fn (Delegation $record): string => $record->state())
                    ->formatStateUsing(fn (string $state): string => __('ui.delegation_state_'.$state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'upcoming' => 'info',
                        default => 'gray',
                    })
                    ->description(fn (Delegation $record): ?string => $record->note),
            ])
            ->actions([
                Tables\Actions\Action::make('revoke')
                    ->label(__('ui.delegation_revoke'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('ui.delegation_revoke_confirm'))
                    ->visible(fn (Delegation $record): bool => auth()->user() !== null && self::service()->canRevoke($record, auth()->user()))
                    ->action(function (Delegation $record): void {
                        try {
                            self::service()->revoke($record, auth()->user());
                            Notification::make()->success()->title(__('ui.delegation_revoked'))->send();
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title(collect($exception->errors())->flatten()->first())->send();
                        }
                    }),
            ])
            ->emptyStateHeading(__('ui.delegations_empty'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageDelegations::route('/'),
        ];
    }
}

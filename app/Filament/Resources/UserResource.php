<?php

namespace App\Filament\Resources;

use App\Enums\UserStatusEnum;
use App\Filament\Concerns\ScopedByVisibility;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers;
use App\Models\User;
use App\Services\RoleGrants;
use App\Support\CompanyEmail;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class UserResource extends Resource
{
    use ScopedByVisibility;

    protected static string $viewAllPermission = 'view_all_users';

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-user';

    protected static ?int $navigationSort = 10;

    public static function getModelLabel(): string
    {
        return __('ui.user');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ui.users');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.user_management');
    }

    public static function getEloquentQuery(): Builder
    {
        return static::applyVisibilityScope(parent::getEloquentQuery())
            ->where('id', '!=', auth()->id())
            ->where('id', '>', 1);
    }

    public static function form(Form $form): Form
    {

        return $form
            ->schema([
                Section::make(__('ui.personal_information'))
                    ->description(__('ui.personal_details'))
                    ->icon('heroicon-o-user')
                    ->columns(2)
                    ->compact()
                    ->schema([
                        TextInput::make('name')
                            ->label(__('ui.name'))
                            ->required()
                            ->maxLength(255)
                            ->autocomplete('name')
                            ->prefixIcon('heroicon-o-user')
                            ->disabledOn('edit'),

                        TextInput::make('title')
                            ->label(__('ui.title'))
                            ->maxLength(255)
                            ->autocomplete('organization-title')
                            ->prefixIcon('heroicon-o-briefcase')
                            ->disabledOn('edit'),

                        TextInput::make('email')
                            ->label(__('ui.email'))
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->autocomplete('email')
                            ->prefixIcon('heroicon-o-envelope')
                            ->disabledOn('edit'),
                    ]),

                Section::make(__('ui.account_settings'))
                    ->description(__('ui.configure_user_account_access'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->columns(2)
                    ->compact()
                    ->schema([
                        Select::make('roles')
                            ->label(__('ui.roles'))
                            // Roles the person already has stay listed even when the
                            // viewer may not decide about them (RoleGrants keeps them).
                            ->relationship('roles', 'name', fn (Builder $query, ?User $record): Builder => $query->whereIn('roles.id', [
                                ...app(RoleGrants::class)->grantable(auth()->user())->pluck('id'),
                                ...($record?->roles->pluck('id') ?? []),
                            ]))
                            ->saveRelationshipsUsing(fn (User $record, ?array $state) => app(RoleGrants::class)->sync(auth()->user(), $record, $state ?? []))
                            ->helperText(fn (): ?string => auth()->user()?->hasRole(RoleGrants::superAdminRole()) ? null : __('ui.roles_only_own_hint'))
                            ->multiple()
                            ->preload()
                            ->required()
                            ->prefixIcon('heroicon-o-shield-check')
                            // Only users with user.role.assign may modify role assignments.
                            // Others see the field disabled (read-only) so they can still view it.
                            ->disabled(fn () => ! auth()->user()?->can('user.role.assign'))
                            ->dehydrated(fn () => (bool) auth()->user()?->can('user.role.assign')),
                    ]),

            ]);

    }

    public static function table(Table $table): Table
    {
        return $table
            // The latest visitors first; those never seen come last.
            ->defaultSort('last_seen_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('roles'))
            ->poll('30s')
            ->paginated([10, 25, 50])
            ->columns([
                Tables\Columns\ViewColumn::make('name')
                    ->label(__('ui.user'))
                    ->view('filament.resources.users.person-column')
                    ->searchable(['name', 'title'])
                    ->sortable(),
                Tables\Columns\TextColumn::make('last_seen_at')
                    ->label(__('ui.user_last_seen'))
                    ->state(fn (User $record): string => match (true) {
                        $record->isOnline() => __('ui.user_online'),
                        $record->last_seen_at !== null => $record->last_seen_at->diffForHumans(),
                        default => __('ui.user_never_seen'),
                    })
                    ->description(fn (User $record): ?string => $record->last_seen_at !== null ? $record->lastSeenViaLabel() : null)
                    ->tooltip(fn (User $record): ?string => $record->last_seen_at?->translatedFormat('j F Y, H:i'))
                    ->badge(fn (User $record): bool => $record->isOnline())
                    ->color(fn (User $record): string => $record->isOnline() ? 'success' : 'gray')
                    ->sortable(),
                Tables\Columns\TextColumn::make('last_login_at')
                    ->label(__('ui.user_last_login'))
                    ->placeholder(__('ui.user_never_seen'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('roles.name')
                    ->label(__('ui.roles'))
                    ->placeholder(__('ui.no_roles_assigned'))
                    ->badge(),
                Tables\Columns\TextColumn::make('email')
                    ->label(__('ui.email'))
                    ->state(fn (User $record): ?string => $record->realEmail())
                    ->placeholder(__('ui.email_status_missing'))
                    ->icon(fn (User $record): ?string => CompanyEmail::isCorporate($record->realEmail()) ? null : 'heroicon-m-exclamation-triangle')
                    ->color(fn (User $record): ?string => CompanyEmail::isCorporate($record->realEmail()) ? null : 'danger')
                    ->tooltip(fn (User $record): ?string => CompanyEmail::isCorporate($record->realEmail()) ? null : __('ui.user_email_not_company_hint'))
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('phone')
                    ->label(__('ui.phone'))
                    ->visible(fn (): bool => ListUsers::maySeePhones())
                    ->state(fn (User $record, ListUsers $livewire): ?string => $livewire->phoneText($record))
                    ->placeholder('—')
                    ->icon(fn (User $record, ListUsers $livewire): ?string => match (true) {
                        blank($record->phone) => null,
                        $livewire->isPhoneRevealed($record) => 'heroicon-m-eye-slash',
                        default => 'heroicon-m-eye',
                    })
                    ->iconPosition('after')
                    ->tooltip(fn (User $record, ListUsers $livewire): ?string => match (true) {
                        blank($record->phone) => null,
                        $livewire->isPhoneRevealed($record) => __('ui.phone_hide'),
                        default => __('ui.phone_show'),
                    })
                    ->disabledClick(fn (User $record): bool => blank($record->phone))
                    ->action(fn (User $record, ListUsers $livewire) => $livewire->togglePhone($record->id))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('ui.status'))
                    ->badge()
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('createdBy.name')
                    ->visible(fn () => auth()->user()->hasRole('super_admin') || auth()->user()->can('view_all_users'))
                    ->label(__('ui.created_by'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('ui.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updatedBy.name')
                    ->label(__('ui.updated_by'))
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label(__('ui.updated_at'))
                    ->getStateUsing(fn ($record) => $record->updated_by ? $record->updated_at : null)
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('email_status')
                    ->label(__('ui.email_status'))
                    ->options(Arr::except(EmployeeResource::emailStatusOptions(), ['duplicate']))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->emailStatus($data['value'])
                        : $query),
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('ui.status'))
                    ->options(UserStatusEnum::class),
                Tables\Filters\Filter::make('unknown_to_hr')
                    ->label(__('ui.users_unknown_to_hr'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->unknownToHr()),
                Tables\Filters\SelectFilter::make('roles')
                    ->label(__('ui.roles'))
                    ->relationship('roles', 'name'),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make(),
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function getRelations(): array
    {
        return [
            // RelationManagers\StaffsRelationManager::class,
            RelationManagers\CompanyAccessRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function canDelete(Model $record): bool
    {
        // Check if the user is trying to delete themselves
        if ($record->id === auth()->id()) {
            return false;
        }

        // Check if the user is a super admin
        if (auth()->user()->hasRole('super_admin')) {
            // Super admin cannot delete if the user is associated with any Area, SubArea, or Task
            if ($record->areas()->exists() || $record->subAreas()->exists() || $record->tickets()->exists()) {
                return false;
            }

            return true;
        }

        // Check if the user is not the creator of the record
        if ($record->created_by !== auth()->id()) {
            return false;
        }

        // Check if the user is associated with any Area, SubArea, or Task
        if ($record->areas()->exists() || $record->subAreas()->exists() || $record->tickets()->exists()) {
            return false;
        }

        return true;
    }

    public static function canCreate(): bool
    {
        return false;
    }
}

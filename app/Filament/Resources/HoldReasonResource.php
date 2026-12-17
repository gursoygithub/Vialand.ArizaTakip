<?php

namespace App\Filament\Resources;

use App\Filament\Resources\HoldReasonResource\Pages;
use App\Models\HoldReason;
use App\Models\TicketHold;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Talep Ayarları › Bekleme Nedenleri: the reasons a request may wait for
 * with the clock stopped. Switched off, never deleted; the system reason
 * ("Talep sahibinden bilgi bekleniyor") can only be renamed.
 */
class HoldReasonResource extends Resource
{
    protected static ?string $model = HoldReason::class;

    protected static ?string $navigationIcon = 'heroicon-o-pause-circle';

    protected static ?int $navigationSort = 45;

    public static function getModelLabel(): string
    {
        return __('ui.hold_reason_model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ui.hold_reasons');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.request_settings');
    }

    public static function form(Form $form): Form
    {
        $isSystem = fn (?HoldReason $record): bool => (bool) $record?->is_system;

        return $form
            ->columns(1)
            ->schema([
                Forms\Components\Placeholder::make('system_note')
                    ->hiddenLabel()
                    ->content(__('ui.hold_reason_system_note'))
                    ->visible($isSystem),

                Forms\Components\TextInput::make('name')
                    ->label(__('ui.name'))
                    ->required()
                    ->maxLength(100)
                    ->unique(ignoreRecord: true),

                Forms\Components\TextInput::make('note_hint')
                    ->label(__('ui.hold_reason_note_hint'))
                    ->helperText(__('ui.hold_reason_note_hint_help'))
                    ->maxLength(255),

                Forms\Components\Toggle::make('waits_for_requester')
                    ->label(__('ui.hold_reason_waits_for_requester'))
                    ->helperText(__('ui.hold_reason_waits_for_requester_help'))
                    ->disabled($isSystem),

                Forms\Components\Toggle::make('is_active')
                    ->label(__('ui.active'))
                    ->helperText(__('ui.hold_reason_active_help'))
                    ->default(true)
                    ->disabled($isSystem),

                Forms\Components\TextInput::make('sort')
                    ->label(__('ui.sort_order'))
                    ->numeric()
                    ->minValue(0)
                    ->default(fn (): int => (int) HoldReason::query()->max('sort') + 10),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->description(__('ui.hold_reasons_hint'))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('ui.name'))
                    ->description(fn (HoldReason $record): ?string => $record->note_hint)
                    ->searchable(),

                Tables\Columns\IconColumn::make('waits_for_requester')
                    ->label(__('ui.hold_reason_waits_for_requester_short'))
                    ->boolean(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label(__('ui.active'))
                    ->boolean(),

                Tables\Columns\TextColumn::make('holds_count')
                    ->label(__('ui.hold_reason_used'))
                    ->state(fn (HoldReason $record): int => TicketHold::query()->where('reason', $record->code)->count())
                    ->numeric(),

                Tables\Columns\TextColumn::make('sort')
                    ->label(__('ui.sort_order'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')->label(__('ui.active')),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageHoldReasons::route('/'),
        ];
    }
}

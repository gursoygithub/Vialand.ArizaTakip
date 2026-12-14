<?php

namespace App\Filament\Pages;

use App\Settings\GeneralSettings;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Pages\SettingsPage;

class ManageGeneralSettings extends SettingsPage
{
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 10;

    protected static string $settings = GeneralSettings::class;

    public static function getNavigationLabel(): string
    {
        return 'Sistem Ayarları';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ui.system');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return auth()->user()?->can('page_ManageGeneralSettings') ?? false;
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make(__('ui.ticket_lifecycle_settings'))
                    ->description(__('ui.ticket_lifecycle_settings_help'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('auto_close_days')
                            ->label(__('ui.auto_close_days'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(30)
                            ->suffix(__('ui.days'))
                            ->required()
                            ->helperText(__('ui.auto_close_days_help')),

                        TextInput::make('reopen_window_days')
                            ->label(__('ui.reopen_window_days'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(90)
                            ->suffix(__('ui.days'))
                            ->required()
                            ->helperText(__('ui.reopen_window_days_help')),

                        TextInput::make('sla_warning_percent')
                            ->label(__('ui.sla_warning_percent'))
                            ->numeric()
                            ->integer()
                            ->minValue(50)
                            ->maxValue(95)
                            ->suffix('%')
                            ->required()
                            ->helperText(__('ui.sla_warning_percent_help')),

                        TextInput::make('max_active_delegations')
                            ->label(__('ui.max_active_delegations'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(20)
                            ->required()
                            ->helperText(__('ui.max_active_delegations_help')),

                        TextInput::make('resolution_grace_percent')
                            ->label(__('ui.resolution_grace_percent'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->required()
                            ->helperText(__('ui.resolution_grace_percent_help')),

                        TextInput::make('sla_escalation_hours')
                            ->label(__('ui.sla_escalation_hours'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(168)
                            ->suffix(__('ui.hours_short'))
                            ->required()
                            ->helperText(__('ui.sla_escalation_hours_help')),
                    ]),

                Section::make(__('ui.mail_settings'))
                    ->description(__('ui.mail_settings_help'))
                    ->schema([
                        TagsInput::make('mail_allowed_domains')
                            ->label(__('ui.mail_allowed_domains'))
                            ->placeholder('ornek.com.tr')
                            ->helperText(__('ui.mail_allowed_domains_help'))
                            ->nestedRecursiveRules(['regex:/^@?[a-z0-9.-]+\.[a-z]{2,}$/i'])
                            ->dehydrateStateUsing(fn (?array $state): array => collect($state)
                                ->map(fn (string $domain): string => strtolower(ltrim(trim($domain), '@')))
                                ->filter()->unique()->values()->all())
                            ->required(),
                    ]),
            ]);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('page_ManageGeneralSettings') ?? false;
    }
}

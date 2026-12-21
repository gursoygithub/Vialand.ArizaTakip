<?php

namespace App\Filament\Resources\TeamResource\RelationManagers;

use App\Enums\ActiveStatusEnum;
use App\Filament\Resources\EmployeeResource;
use App\Filament\Resources\TeamResource\Pages\ViewTeam;
use App\Models\Employee;
use App\Services\WorkCalendarService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The team's members with today's plan from HR and whether they work right
 * now, on the team's page only (members are edited in the form).
 */
class MembersTodayRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    protected static ?string $icon = 'heroicon-o-clock';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('ui.team_members_today');
    }

    protected function getTableHeading(): string|Htmlable|null
    {
        return __('ui.team_members_today');
    }

    private function description(): string
    {
        return __('ui.team_members_today_hint');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $pageClass === ViewTeam::class;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $calendar = app(WorkCalendarService::class);
        $memo = [];
        $today = function (Employee $employee) use ($calendar, &$memo): ?array {
            return ($memo['plan'.$employee->id] ??= [$calendar->dayPlans($employee, null, 1)[0] ?? null])[0];
        };
        $status = function (Employee $employee) use ($calendar, &$memo): ?string {
            return ($memo['now'.$employee->id] ??= [$calendar->statusAt($employee)])[0];
        };

        return $table
            ->description($this->description())
            ->modifyQueryUsing(fn (Builder $query) => $query->where('employees.status', ActiveStatusEnum::ACTIVE)->with('company'))
            ->defaultSort('name')
            ->paginated(false)
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('ui.name'))
                    ->description(fn (Employee $record): ?string => $record->title)
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('company.name')
                    ->label(__('ui.company'))
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('today_plan')
                    ->label(__('ui.work_plan_today'))
                    ->state(fn (Employee $record): string => $today($record)['label'] ?? __('ui.availability_no_plan'))
                    ->color(fn (Employee $record): string => $today($record)['tone'] ?? 'gray')
                    ->badge(),

                Tables\Columns\TextColumn::make('now')
                    ->label(__('ui.work_plan_now'))
                    ->state(fn (Employee $record): string => match ($status($record)) {
                        WorkCalendarService::WORKING => __('ui.availability_working'),
                        WorkCalendarService::LEAVE => __('ui.shift_day_leave'),
                        WorkCalendarService::OFF => __('ui.availability_off'),
                        default => '—',
                    })
                    ->description(fn (Employee $record): ?string => $status($record) === WorkCalendarService::OFF ? $calendar->nextShiftLabel($record) : null)
                    ->color(fn (Employee $record): string => match ($status($record)) {
                        WorkCalendarService::WORKING => 'success',
                        WorkCalendarService::LEAVE => 'warning',
                        default => 'gray',
                    })
                    ->badge(),
            ])
            ->recordUrl(fn (Employee $record): ?string => EmployeeResource::canView($record)
                ? EmployeeResource::getUrl('view', ['record' => $record])
                : null);
    }
}

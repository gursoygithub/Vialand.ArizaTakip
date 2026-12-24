<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Models\User;
use App\Models\WorkCalendar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives every active team that has no calendar the standard one. HR's plans
 * always come first; the calendar only counts for people and days HR sent
 * no plan for. Without one such a person keeps the team's clock running
 * around the clock. Teams that already have a calendar are left alone.
 */
class FallbackCalendarCommand extends Command
{
    protected $signature = 'teams:fallback-calendar';

    protected $description = 'Takvimi olmayan ekiplere yedek takvimi (Hafta içi 08:30-18:00) bağlar';

    public function handle(): int
    {
        $admin = User::withoutGlobalScopes()->where('username', config('app.admin.username'))->first();

        if ($admin === null) {
            $this->components->error('Sistem yöneticisi (SA) bulunamadı; önce kurulumu tamamlayın.');

            return self::FAILURE;
        }

        // Author columns and the change history name this account.
        auth()->setUser($admin);

        $teams = Team::query()->where('is_active', true)->whereNull('work_calendar_id')->orderBy('name')->get();

        if ($teams->isEmpty()) {
            $this->components->info('Bütün aktif ekiplerin takvimi var; değişiklik yapılmadı.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($teams): void {
            $calendar = WorkCalendar::standard();

            foreach ($teams as $team) {
                $team->update(['work_calendar_id' => $calendar->id]);
                $this->components->twoColumnDetail($team->name, $calendar->name);
            }
        });

        $this->components->info("Yedek takvim bağlanan ekip: {$teams->count()}");

        return self::SUCCESS;
    }
}

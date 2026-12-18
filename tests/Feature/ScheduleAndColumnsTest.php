<?php

namespace Tests\Feature;

use App\Enums\BreachAttributionEnum;
use App\Enums\ExemptionReasonEnum;
use App\Enums\ExemptionStatusEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\SlaCycleOutcomeEnum;
use App\Models\TicketApproval;
use App\Models\TicketSlaCycle;
use App\Models\TicketStatusHistory;
use App\Services\DelegationService;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\TestCase;

/**
 * Things SQLite tests do not catch on their own: MySQL refuses a value
 * longer than its column (resolving failed on 18.12.2026), and a
 * scheduled closure returning false is logged as a failed run every time.
 */
class ScheduleAndColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_fixed_value_fits_its_column(): void
    {
        $constants = fn (string $class, string $prefix): array => array_values(array_filter(
            (new ReflectionClass($class))->getConstants(),
            fn ($value, string $name): bool => str_starts_with($name, $prefix) && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        ));
        $values = fn (string $enum): array => array_map(fn ($case) => $case->value, $enum::cases());

        $columns = [
            'ticket_sla_pauses.kind' => $constants(TicketSlaCycle::class, 'PAUSE_'),
            'ticket_sla_cycles.pause_kind' => $constants(TicketSlaCycle::class, 'PAUSE_'),
            'ticket_sla_cycles.outcome' => $values(SlaCycleOutcomeEnum::class),
            'ticket_sla_cycles.breach_attribution' => $values(BreachAttributionEnum::class),
            'ticket_status_histories.kind' => $constants(TicketStatusHistory::class, 'KIND_'),
            'ticket_approvals.status' => [TicketApproval::PENDING, TicketApproval::APPROVED, TicketApproval::DECLINED, TicketApproval::CANCELLED],
            'ticket_approvals.source' => $constants(TicketApproval::class, 'SOURCE_'),
            'delegations.notify_mode' => $constants(DelegationService::class, 'NOTIFY_'),
            'sla_exemptions.reason' => $values(ExemptionReasonEnum::class),
            'sla_exemptions.status' => $values(ExemptionStatusEnum::class),
            'tickets.closure_reason' => [...$values(RejectionReasonEnum::class), 'cancelled', 'approval_declined'],
        ];

        // SQLite keeps no lengths: read them from the migrations (the last
        // definition of a column wins, as on MySQL).
        $lengths = [];
        foreach (glob(database_path('migrations/*.php')) as $file) {
            preg_match_all("/Schema::(?:create|table)\\('([a-z_]+)'(.*?)\\n        \\}\\);/s", explode('function down', file_get_contents($file))[0], $blocks, PREG_SET_ORDER);
            foreach ($blocks as [, $table, $body]) {
                preg_match_all("/string\\('([a-z_]+)', (\\d+)\\)/", $body, $strings, PREG_SET_ORDER);
                foreach ($strings as [, $name, $length]) {
                    $lengths["{$table}.{$name}"] = (int) $length;
                }
            }
        }

        foreach ($columns as $column => $written) {
            $this->assertNotEmpty($written, $column);
            $this->assertArrayHasKey($column, $lengths, "{$column}: no length found in the migrations");

            foreach ($written as $value) {
                $this->assertLessThanOrEqual($lengths[$column], mb_strlen($value), "{$column}: '{$value}' is longer than {$lengths[$column]}");
            }
        }
    }

    public function test_scheduled_closures_report_success(): void
    {
        // The schedule is built when Artisan starts.
        $this->artisan('schedule:list')->assertSuccessful();
        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event instanceof CallbackEvent);

        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $event->run($this->app);
            $this->assertSame(0, $event->exitCode, ($event->description ?? 'closure').' reports a failed run');
        }
    }
}

<?php

use App\Enums\SystemCheckEnum;
use App\Exceptions\TicketWorkflowException;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthenticateMobileUser;
use App\Http\Middleware\EnsureAccountOpen;
use App\Http\Middleware\RecordPresence;
use App\Http\Middleware\SecurityHeaders;
use App\Jobs\ProcessTeamTicketSla;
use App\Models\FcmToken;
use App\Services\ApprovalService;
use App\Services\SystemHealth;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        health: '/up',
        // No session, no sign-in: it must answer when those are down.
        then: fn () => Route::get('/health', HealthController::class)->name('health'),
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn (): string => route('login'));
    })
    ->withSchedule(callback: function (Schedule $schedule): void {
        // Personnel: the old MSSQL view (HR_SOURCE=mssql) or GYS.HR's Kafka
        // feed, consumed by the hr-consumer Supervisor program (HR_SOURCE=kafka).
        $schedule->command('hr:maintain-personnel')
            ->everyFiveMinutes()
            ->timezone(config('app.timezone', 'UTC'))
            ->when(fn (): bool => config('hr.source') === 'kafka')
            ->withoutOverlapping();

        // HR's work calendar (shifts, leave): people's own SLA time.
        $schedule->command('hr:consume-work-calendar')
            ->everyFiveMinutes()
            ->when(fn (): bool => config('hr.source') === 'kafka' && filled(config('hr.kafka.work_calendar_topic')) && ! config('hr.kafka.paused'))
            ->withoutOverlapping(30);

        // HR's organization units and the teams linked to them.
        $schedule->command('hr:sync-units')
            ->hourly()
            ->timezone(config('app.timezone', 'UTC'))
            ->when(fn (): bool => config('hr.source') === 'kafka' && filled(config('hr.kafka.events_topic')))
            ->withoutOverlapping();

        $schedule->command('employee:sync')
            ->when(fn (): bool => config('hr.source') !== 'kafka')
            ->everyFiveMinutes()
            ->timezone(timezone: config('app.timezone', 'UTC'))
            ->onSuccess(callback: function (): void {
                info(message: 'Personel senkronizasyon komutu başarıyla tamamlandı.');
            })
            ->onFailure(callback: function (): void {
                info(message: 'Personel senkronizasyon komutu başarısız oldu.');
            });

        // Team tickets: response/resolution breaches, 80% warning, auto-close.
        $schedule->job(new ProcessTeamTicketSla)
            ->everyFiveMinutes()
            ->timezone(config('app.timezone', 'UTC'))
            ->name('process-team-ticket-sla')
            ->withoutOverlapping();

        // Approvers who left or lost their account: the level goes to whoever
        // decides it now.
        $schedule->call(fn () => SystemHealth::watch(SystemCheckEnum::Approvals, fn (): int => app(ApprovalService::class)->refreshStuck()))
            ->everyFifteenMinutes()
            ->timezone(config('app.timezone', 'UTC'))
            ->name('approval-refresh')
            ->withoutOverlapping();

        // Approvers who have not decided for a working day hear again.
        $schedule->call(fn () => app(ApprovalService::class)->remind())
            ->hourly()
            ->weekdays()
            ->between('09:00', '17:00')
            ->timezone(config('app.timezone', 'UTC'))
            ->name('approval-reminders')
            ->withoutOverlapping();

        // Old log rows, read notices and past calendar days (after the backup).
        $schedule->command('system:prune')
            ->dailyAt('04:00')
            ->timezone(config('app.timezone', 'UTC'))
            ->withoutOverlapping();

        // Encrypted database backup (config/backup.php).
        $schedule->command('db:backup')
            ->dailyAt(config('backup.time', '03:00'))
            ->timezone(config('app.timezone', 'UTC'))
            ->when(fn (): bool => (bool) config('backup.enabled'))
            ->withoutOverlapping();

        // Phones that stopped registering get no more pushes.
        $schedule->call(fn () => FcmToken::retireUnused())
            ->dailyAt('04:00')
            ->timezone(config('app.timezone', 'UTC'))
            ->name('retire-unused-devices');

        // Is everything above still working, and mail, files and disk with it?
        // On its own process: waiting for a dead service holds up nothing.
        $schedule->command('system:check --due')
            ->everyMinute()
            ->runInBackground()
            ->withoutOverlapping(5)
            ->timezone(config('app.timezone', 'UTC'));

        // Yarının log dosyasını önceden oluştur
        $schedule->call(function () {
            $tomorrow = now()->addDay()->format('Y-m-d');
            $file = storage_path("logs/laravel-{$tomorrow}.log");
            if (! file_exists($file)) {
                touch($file);
                chmod($file, 0777);
            }
        })->dailyAt('23:55');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // The proxy tells us who asks and over what; never which site we are
        // (X-Forwarded-Host/-Prefix), or links could be made to point elsewhere.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $middleware->append(SecurityHeaders::class);
        // Livewire's own requests (an open page) come through the web group.
        $middleware->appendToGroup('web', [EnsureAccountOpen::class, RecordPresence::class]);
        // Before anything that asks who is signed in and what they may do.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureAccountOpen::class);
        $middleware->alias(['mobile.auth' => AuthenticateMobileUser::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Mobile API: always JSON, in Turkish, never a stack trace.
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/*'));

        $exceptions->render(function (TicketWorkflowException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage(), 'code' => 'workflow', 'field' => $exception->field], 422);
            }
        });

        $exceptions->render(function (ModelNotFoundException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('ui.mobile_not_found'), 'code' => 'not_found'], 404);
            }
        });

        $exceptions->render(function (AuthorizationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('ui.mobile_forbidden'), 'code' => 'forbidden'], 403);
            }
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            // Maintenance (deploys): the app shows a friendly message and may
            // retry after the Retry-After seconds.
            if ($request->is('api/*') && $exception->getStatusCode() === 503) {
                return response()->json(['message' => __('ui.mobile_maintenance'), 'code' => 'maintenance'], 503, $exception->getHeaders());
            }

            if ($request->is('api/*') && in_array($exception->getStatusCode(), [403, 404], true)) {
                return $exception->getStatusCode() === 404
                    ? response()->json(['message' => __('ui.mobile_not_found'), 'code' => 'not_found'], 404)
                    : response()->json(['message' => __('ui.mobile_forbidden'), 'code' => 'forbidden'], 403);
            }
        });
    })->create();

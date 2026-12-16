<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo('/auth/login');
    })
    ->withSchedule(callback: function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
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
            ->onFailure(callback: function ():void {
                info(message: 'Personel senkronizasyon komutu başarısız oldu.');
            });

        // Team tickets: response/resolution breaches, 80% warning, auto-close.
        $schedule->job(new \App\Jobs\ProcessTeamTicketSla())
            ->everyFiveMinutes()
            ->timezone(config('app.timezone', 'UTC'))
            ->name('process-team-ticket-sla')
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
        $schedule->call(fn () => \App\Models\FcmToken::retireUnused())
            ->dailyAt('04:00')
            ->timezone(config('app.timezone', 'UTC'))
            ->name('retire-unused-devices');

        // Yarının log dosyasını önceden oluştur
        $schedule->call(function () {
            $tomorrow = now()->addDay()->format('Y-m-d');
            $file = storage_path("logs/laravel-{$tomorrow}.log");
            if (!file_exists($file)) {
                touch($file);
                chmod($file, 0777);
            }
        })->dailyAt('23:55');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->alias(['mobile.auth' => \App\Http\Middleware\AuthenticateMobileUser::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Mobile API: always JSON, in Turkish, never a stack trace.
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request): bool => $request->is('api/*'));

        $exceptions->render(function (\App\Exceptions\TicketWorkflowException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage(), 'code' => 'workflow', 'field' => $exception->field], 422);
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('ui.mobile_not_found'), 'code' => 'not_found'], 404);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\Access\AuthorizationException $exception, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('ui.mobile_forbidden'), 'code' => 'forbidden'], 403);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception, \Illuminate\Http\Request $request) {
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

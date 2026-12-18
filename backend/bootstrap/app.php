<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        // Run the command-based scheduler every minute
        // withoutOverlapping(5): bound the mutex TTL to 5 minutes. With the
        // 1440-minute default, a scheduler container killed mid-run (e.g. during
        // a redeploy) leaks the lock into Redis and silently blocks ALL future
        // dispatches for up to 24h. Both events finish in ~1s, so 5 minutes is safe.
        $schedule->command('scheduled-tasks:run')->everyMinute()->withoutOverlapping(5);

        // Run the job-based scheduler every minute (alternative approach)
        $schedule->job(new \App\Jobs\CheckScheduledTasksJob)->everyMinute()->withoutOverlapping(5);

        // Register heartbeat worker job
        $schedule->job(new \App\Jobs\WorkerHeartbeatJob)->everyMinute();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(HandleCors::class);
        $middleware->prependToGroup('api', [
            \App\Http\Middleware\ForceJsonResponse::class,
        ]);
        $middleware->appendToGroup('api', [
            \App\Http\Middleware\AuditLogMiddleware::class,
        ]);
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureUserRole::class,
            'site-token' => \App\Http\Middleware\EnsureSiteToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->reportable(function (\Throwable $e) {
            try {
                $service = app(\App\Services\EventTriggerService::class);
                $service->handle('application_error', [
                    'error_message' => $e->getMessage(),
                ]);
            } catch (\Throwable $inner) {
                // Prevent infinite loops if the trigger itself fails
                \Log::warning('EventTrigger for application_error failed: ' . $inner->getMessage());
            }
        });
    })->create();

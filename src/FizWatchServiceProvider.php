<?php

namespace FizWatch;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;

class FizWatchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/fizwatch.php', 'fizwatch');

        $this->app->singleton(FizWatch::class, function ($app) {
            return new FizWatch(
                url: $app['config']->get('fizwatch.url'),
                key: $app['config']->get('fizwatch.key'),
                timeout: (int) $app['config']->get('fizwatch.timeout', 5),
                sensitiveFields: $app['config']->get('fizwatch.sensitive_fields', []),
                sensitiveHeaders: $app['config']->get('fizwatch.sensitive_headers', []),
                ignoredExceptions: $app['config']->get('fizwatch.ignored_exceptions', []),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/fizwatch.php' => config_path('fizwatch.php'),
            ], 'fizwatch-config');

            $this->commands([
                Commands\ReportPackagesCommand::class,
                Commands\TestCommand::class,
            ]);
        }

        $this->registerExceptionHandler();
        $this->schedulePackageReport();
    }

    /**
     * Backup for the deploy step, in apps whose server runs Laravel's scheduler.
     */
    private function schedulePackageReport(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $key = (string) config('fizwatch.key');

            if ($key === '' || ! config('fizwatch.report_packages.enabled', true)) {
                return;
            }

            // Spread by key so that every app doesn't report in the same minute.
            $minute = crc32($key) % 120;

            $schedule->command('fizwatch:report-packages --source=schedule')
                ->dailyAt(sprintf('%02d:%02d', 21 + intdiv($minute, 60), $minute % 60))
                // In the foreground, Laravel reports a failure as an exception of the app itself.
                ->runInBackground();
        });
    }

    private function registerExceptionHandler(): void
    {
        try {
            $handler = $this->app->make(ExceptionHandler::class);

            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (\Throwable $e) {
                    $this->app->make(FizWatch::class)->captureException($e);
                });
            }
        } catch (\Throwable $ignored) {
            // If we can't register, fail silently.
        }
    }
}

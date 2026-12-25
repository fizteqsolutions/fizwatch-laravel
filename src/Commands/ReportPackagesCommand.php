<?php

namespace FizWatch\Commands;

use FizWatch\FizWatch;
use FizWatch\LockFileReader;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class ReportPackagesCommand extends Command
{
    private const SOURCES = ['deploy', 'schedule', 'manual'];

    /** Seconds to wait after the first and second failed attempt. */
    private const RETRY_DELAYS = [2, 5];

    protected $signature = 'fizwatch:report-packages {--source=manual : What started the report: deploy, schedule or manual}';

    protected $description = 'Send the installed Composer and npm packages to FizWatch';

    public function handle(FizWatch $fizwatch): int
    {
        $source = $this->option('source');

        if (! in_array($source, self::SOURCES, true)) {
            $this->error('The source must be deploy, schedule or manual.');

            return self::FAILURE;
        }

        $skipReason = $this->skipReason($fizwatch);

        if ($skipReason !== null) {
            $this->line("Packages not sent: {$skipReason}");

            return self::SUCCESS;
        }

        try {
            $reader = new LockFileReader(base_path(), (array) config('fizwatch.report_packages.private', []));
            $payload = [
                'source' => $source,
                'app_url' => config('app.url'),
                'composer' => $reader->composer(),
                'npm' => $reader->npm(),
            ];
            $failure = $this->send($fizwatch, $payload);
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        }

        if ($failure !== null) {
            $this->error("Packages not sent to FizWatch: {$failure}");
            Log::warning('FizWatch: packages not sent', ['reason' => $failure]);

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Sent %d Composer and %s npm packages to FizWatch.',
            count($payload['composer']),
            $payload['npm'] === null ? 'no' : count($payload['npm'])
        ));

        return self::SUCCESS;
    }

    private function skipReason(FizWatch $fizwatch): ?string
    {
        if (! config('fizwatch.report_packages.enabled', true)) {
            return 'package reports are turned off.';
        }

        if (! $fizwatch->isConfigured()) {
            return 'FIZWATCH_URL or FIZWATCH_KEY is not set.';
        }

        $environments = (array) config('fizwatch.report_packages.environments', ['production', 'live']);

        if (! in_array(app()->environment(), $environments, true)) {
            return 'the "' . app()->environment() . '" environment is not listed in fizwatch.report_packages.environments.';
        }

        return null;
    }

    /**
     * @return string|null Why it failed, or null when FizWatch accepted the list.
     */
    private function send(FizWatch $fizwatch, array $payload): ?string
    {
        $failure = null;

        for ($attempt = 0; $attempt <= count(self::RETRY_DELAYS); $attempt++) {
            if ($attempt > 0) {
                $this->pause(self::RETRY_DELAYS[$attempt - 1]);
            }

            try {
                $response = $fizwatch->sendPackages($payload);
            } catch (ConnectionException $e) {
                $failure = $e->getMessage();

                continue;
            }

            if ($response->status() === 202) {
                return null;
            }

            $failure = "it answered with HTTP {$response->status()}." . $this->explanation($response);

            if (! $response->serverError()) {
                break;
            }
        }

        return $failure;
    }

    /**
     * FizWatch names the package it could not accept.
     */
    private function explanation(Response $response): string
    {
        $message = $response->status() === 422 ? $response->json('message') : null;

        return is_string($message) ? ' ' . substr($message, 0, 300) : '';
    }

    private function pause(int $seconds): void
    {
        // Laravel 8 and 9 don't have the Sleep class.
        class_exists(Sleep::class) ? Sleep::for($seconds)->seconds() : sleep($seconds);
    }
}

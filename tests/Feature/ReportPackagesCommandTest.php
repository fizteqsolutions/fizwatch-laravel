<?php

namespace FizWatch\Tests\Feature;

use FizWatch\FizWatchServiceProvider;
use FizWatch\Tests\WritesLockFiles;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ReportPackagesCommandTest extends TestCase
{
    use WritesLockFiles;

    protected function setUp(): void
    {
        $this->createDirectory();
        parent::setUp();

        $this->app->setBasePath($this->directory);
        $this->app['env'] = 'production';
        config([
            'fizwatch.url' => 'https://fizwatch.test/',
            'fizwatch.key' => 'fiz_secret_key',
            'app.url' => 'https://shop.test',
        ]);
        $this->app->forgetInstance(\FizWatch\FizWatch::class);

        Sleep::fake();
        Http::preventStrayRequests();
        $this->writeComposer([$this->composerPackage('laravel/framework', 'v13.46.0')], [], ['laravel/framework' => '^13.0']);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removeDirectory();
    }

    protected function getPackageProviders($app): array
    {
        return [FizWatchServiceProvider::class];
    }

    public function test_sends_the_packages(): void
    {
        $this->writeNpm(['' => ['dependencies' => ['axios' => '^1']], 'node_modules/axios' => $this->npmEntry('1.6.0')]);
        Http::fake(['*' => Http::response(['status' => 'accepted'], 202)]);

        $this->artisan('fizwatch:report-packages', ['--source' => 'deploy'])
            ->expectsOutput('Sent 1 Composer and 1 npm packages to FizWatch.')
            ->assertExitCode(0);

        Http::assertSent(function (Request $request) {
            $this->assertSame('https://fizwatch.test/api/v1/packages', $request->url());
            $this->assertSame(['fiz_secret_key'], $request->header('X-FizWatch-Key'));
            $this->assertSame([
                'source' => 'deploy',
                'app_url' => 'https://shop.test',
                'composer' => [['name' => 'laravel/framework', 'version' => 'v13.46.0', 'dev' => false, 'direct' => true, 'public' => true]],
                'npm' => [['name' => 'axios', 'version' => '1.6.0', 'dev' => false, 'direct' => true, 'public' => true]],
            ], $request->data());

            return true;
        });
    }

    public function test_an_app_without_npm_says_so(): void
    {
        Http::fake(['*' => Http::response([], 202)]);

        $this->artisan('fizwatch:report-packages')->assertExitCode(0);

        Http::assertSent(fn (Request $request) => $request['npm'] === null && $request['source'] === 'manual');
    }

    #[DataProvider('reasonsToSkip')]
    public function test_skips_quietly(array $config, string $environment, string $reason): void
    {
        config($config);
        $this->app->forgetInstance(\FizWatch\FizWatch::class);
        $this->app['env'] = $environment;

        $this->artisan('fizwatch:report-packages')->expectsOutputToContain($reason)->assertExitCode(0);

        Http::assertNothingSent();
    }

    public static function reasonsToSkip(): array
    {
        return [
            'turned off' => [['fizwatch.report_packages.enabled' => false], 'production', 'turned off'],
            'no key' => [['fizwatch.key' => null], 'production', 'not set'],
            'no url' => [['fizwatch.url' => ''], 'production', 'not set'],
            'staging' => [[], 'staging', '"staging" environment'],
            'local' => [[], 'local', '"local" environment'],
        ];
    }

    public function test_the_live_environment_reports_too(): void
    {
        $this->app['env'] = 'live';
        Http::fake(['*' => Http::response([], 202)]);

        $this->artisan('fizwatch:report-packages')->assertExitCode(0);

        Http::assertSentCount(1);
    }

    public function test_tries_again_after_a_server_error(): void
    {
        Http::fakeSequence()->push('', 500)->push([], 202);

        $this->artisan('fizwatch:report-packages')->assertExitCode(0);

        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(2)->seconds()]);
    }

    public function test_gives_up_after_three_attempts(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        Log::spy();

        $this->artisan('fizwatch:report-packages')->expectsOutputToContain('HTTP 503')->assertExitCode(1);

        Http::assertSentCount(3);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_refused_connection_is_retried(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });

        $this->artisan('fizwatch:report-packages')->expectsOutputToContain('Connection refused')->assertExitCode(1);

        $this->assertSame(3, $attempts);
    }

    public function test_a_wrong_key_is_not_retried_and_never_shown(): void
    {
        Http::fake(['*' => Http::response(['error' => 'Invalid API key'], 401)]);
        Log::spy();

        $this->artisan('fizwatch:report-packages')
            ->expectsOutputToContain('HTTP 401')
            ->doesntExpectOutputToContain('fiz_secret_key')
            ->assertExitCode(1);

        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => ! str_contains($message . json_encode($context), 'fiz_secret_key'))->once();
    }

    public function test_shows_which_package_was_refused(): void
    {
        Http::fake(['*' => Http::response(['message' => 'The composer list has an invalid entry at position 3 (a b).'], 422)]);

        $this->artisan('fizwatch:report-packages')->expectsOutputToContain('position 3 (a b)')->assertExitCode(1);

        Http::assertSentCount(1);
    }

    public function test_an_unreadable_lock_file_sends_nothing(): void
    {
        $this->write('package-lock.json', '{broken');

        $this->artisan('fizwatch:report-packages')->expectsOutputToContain('package-lock.json')->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_an_unknown_source_is_refused(): void
    {
        $this->artisan('fizwatch:report-packages', ['--source' => 'cron'])->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_private_patterns_come_from_the_config(): void
    {
        config(['fizwatch.report_packages.private' => ['laravel/*']]);
        Http::fake(['*' => Http::response([], 202)]);

        $this->artisan('fizwatch:report-packages')->assertExitCode(0);

        Http::assertSent(fn (Request $request) => $request['composer'][0]['public'] === false);
    }

    public function test_is_scheduled_once_a_day_in_the_evening(): void
    {
        foreach (['fiz_a', 'fiz_b', 'fiz_c', 'fiz_d'] as $key) {
            config(['fizwatch.key' => $key]);
            $this->app->forgetInstance(Schedule::class);

            $events = $this->reportEvents();
            $this->assertCount(1, $events);
            $this->assertMatchesRegularExpression('/^[0-5]?\d 2[12] \* \* \*$/', $events[0]->expression);
            $this->assertTrue($events[0]->runInBackground);
        }
    }

    public function test_is_not_scheduled_without_a_key_or_when_turned_off(): void
    {
        config(['fizwatch.key' => null]);
        $this->assertCount(0, $this->reportEvents());

        config(['fizwatch.key' => 'fiz_a', 'fizwatch.report_packages.enabled' => false]);
        $this->app->forgetInstance(Schedule::class);
        $this->assertCount(0, $this->reportEvents());
    }

    private function reportEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn ($event) => str_contains((string) $event->command, 'fizwatch:report-packages --source=schedule')
        ));
    }
}

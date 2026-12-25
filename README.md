# FizWatch Laravel

Laravel client package for [FizWatch](https://github.com/fizteqsolutions/fizwatch) error tracking. Captures exceptions and sends them to your FizWatch instance automatically.

Supports Laravel 8 through 13.

## Installation

```bash
composer require fizteqsolutions/fizwatch-laravel
```

The service provider is auto-discovered — no manual registration needed.

## Configuration

Add these two variables to your `.env` file:

```env
FIZWATCH_URL=https://your-fizwatch-instance.com
FIZWATCH_KEY=fiz_your_project_api_key
```

Both are required. If either is missing, the package does nothing — no HTTP calls, no logs, no interference with your application.

### Publishing the config (optional)

```bash
php artisan vendor:publish --tag=fizwatch-config
```

This publishes `config/fizwatch.php` where you can customize:

- **`timeout`** — HTTP timeout in seconds (default: 5)
- **`sensitive_fields`** — Request body/query fields replaced with `[Filtered]` before sending (default: `_token`, `password`, `password_confirmation`, `credit_card`, `ssn`, `secret`)
- **`sensitive_headers`** — HTTP headers replaced with `[Filtered]` (default: `authorization`, `cookie`, `set-cookie`)
- **`ignored_exceptions`** — Exception classes that should not be reported to FizWatch (default: none)
- **`report_packages`** — Package reports, see [Reporting packages](#reporting-packages)

### Filtering exceptions

If certain exceptions are too noisy (e.g., OAuth errors from mobile apps), you can ignore them entirely. First publish the config, then add exception classes to the `ignored_exceptions` array:

```php
// config/fizwatch.php

'ignored_exceptions' => [
    \League\OAuth2\Server\Exception\OAuthServerException::class,
    \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
],
```

Uses `instanceof` matching — adding a parent class also ignores all of its subclasses.

## Testing your integration

```bash
php artisan fizwatch:test
```

This sends a test exception to your FizWatch instance. You should see it appear on your dashboard immediately.

## Reporting packages

FizWatch can list the Composer and npm packages of your app and check them every night for security advisories. For that, the app has to send its package list. There are two ways, and you can use both:

| | Set up | When it sends |
|---|---|---|
| **Deploy step** (recommended) | Add it once to each project's deploy script | Right after every deploy |
| **Daily schedule** | Nothing, if the server already runs Laravel's scheduler | Once a day, between 21:00 and 23:00 in the app's scheduler timezone |

The nightly check runs on the FizWatch server. It covers every project that has sent its list at least once, whether or not the app has a cron.

### Deploy step

With [Deployer](https://deployer.org), add this to `deploy.php`:

```php
task('fizwatch:packages', function () {
    writeln(run('{{bin/php}} {{current_path}}/artisan fizwatch:report-packages --source=deploy || true'));
})->desc('Send the package list to FizWatch');

after('deploy:success', 'fizwatch:packages');
```

`|| true` keeps a deploy from failing when FizWatch can't be reached. With another deploy tool, run this as the last step, in the new release:

```bash
php artisan fizwatch:report-packages --source=deploy || true
```

Projects without a cron rely on this step alone.

### Daily schedule

The package adds the daily report to Laravel's scheduler by itself. You don't have to change any code or config, even if you published `config/fizwatch.php` with an older version. Each project gets its own fixed minute, so they don't all report at once.

The package can't create the cron entry that runs the scheduler. If the server doesn't have it yet, add [Laravel's usual one](https://laravel.com/docs/scheduling#running-the-scheduler):

```
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

`php artisan schedule:list` shows `fizwatch:report-packages` when it is registered.

### Requirements

- `FIZWATCH_URL` and `FIZWATCH_KEY` are set.
- `APP_ENV` is `production` or `live`. Other environments are skipped unless you list them in the config, see [Settings](#settings).
- `composer.lock` is on the server. `package-lock.json` is optional and must be version 2 or 3 (npm 7 or newer). If a file can't be read, nothing is sent.

To send the list by hand, or to see why it isn't sent, run `php artisan fizwatch:report-packages`. Failed reports are also written to the app's log as a warning.

### What is sent

The name and version of each package, whether it is a dev or a direct dependency, whether it comes from the public registry, and `APP_URL`. The lock files themselves, download links and repository addresses are never sent.

### Settings

To report from other environments, change the list in the published config. `FIZWATCH_REPORT_PACKAGES=false` in `.env` turns reports off, both the daily one and the deploy step.

```php
// config/fizwatch.php

'report_packages' => [
    'enabled' => env('FIZWATCH_REPORT_PACKAGES', true),
    'environments' => ['production', 'live'],
    'private' => ['@acme/*'],
],
```

`private` is for private npm packages hosted on registry.npmjs.org, which can't be recognised from the lock file. FizWatch lists private packages but never looks them up on Packagist or npm. Packages from your own repositories or registries are treated as private automatically.

## How it works

The package hooks into Laravel's exception handler via `reportable()`. When an exception occurs:

1. If `FIZWATCH_URL` or `FIZWATCH_KEY` is not set — does nothing
2. Builds a payload with the exception details, stacktrace, environment info, and HTTP request data
3. Sends it to the FizWatch API
4. If anything fails — fails silently, no logs, no side effects

Normal Laravel error logging is never affected. The package works alongside other error tracking tools (like Sentry) without conflict.

## What gets sent

Each error report includes:

- **Exception** — class, message, file, line
- **Stacktrace** — up to 50 frames
- **Environment** — PHP version, server OS, Laravel environment
- **HTTP Request** (when available) — method, URL, headers, body, query params (with sensitive fields filtered)

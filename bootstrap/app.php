<?php

use App\Console\Commands\ReconcilePayments;
use App\Console\Commands\RefreshExchangeRates;
use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\RequirePanelAuth;
use App\Http\Middleware\VerifyPayPalWebhookSignature;
use App\Http\Middleware\VerifyStripeWebhookSignature;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Providers cannot present a CSRF token. Signature verification is what
        // authenticates these routes, and it runs before anything else.
        $middleware->validateCsrfTokens(except: ['webhooks/*']);

        // First in, so every log line and audit row from this request — webhook
        // included — is stamped with the same trace id.
        $middleware->prepend(AssignCorrelationId::class);

        $middleware->alias([
            'webhook.stripe' => VerifyStripeWebhookSignature::class,
            'webhook.paypal' => VerifyPayPalWebhookSignature::class,
            'panel.auth' => RequirePanelAuth::class,
        ]);

        // Codespaces (and any other reverse proxy) terminates TLS in front of
        // us. Without this, generated URLs come out as http and the redirect
        // after login bounces the browser out of the forwarded port.
        $middleware->trustProxies(at: '*');
    })
    ->withSchedule(function (Schedule $schedule) {
        // Rates are snapshotted per order, but the table still needs fresh data
        // for orders created later today.
        $schedule->command(RefreshExchangeRates::class)->hourly()->withoutOverlapping();

        // Nightly three-way check between our ledger and both providers.
        $schedule->command(ReconcilePayments::class, ['--days' => 2])
            ->dailyAt('03:15')
            ->withoutOverlapping();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

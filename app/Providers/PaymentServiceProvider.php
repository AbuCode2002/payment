<?php

declare(strict_types=1);

namespace App\Providers;

use App\Chaos\ChaosMonkey;
use App\Currency\Contracts\ExchangeRateProvider;
use App\Currency\OpenErApiRateProvider;
use App\Enums\Provider;
use App\Payments\Providers\PayPalProvider;
use App\Payments\Providers\ProviderRegistry;
use App\Payments\Providers\StripeProvider;
use App\Payments\Services\PaymentAuditLogger;
use App\Payments\Webhooks\Handlers\PayPalWebhookHandler;
use App\Payments\Webhooks\Handlers\StripeWebhookHandler;
use App\Payments\Webhooks\WebhookProcessor;
use App\Sandbox\ProviderSimulator;
use App\Support\CorrelationId;
use Illuminate\Support\ServiceProvider;

class PaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One id per request/job, shared by every log line and audit row it
        // produces.
        $this->app->scoped(CorrelationId::class);

        // Singleton so a forced chaos mode set by middleware is visible to the
        // provider call later in the same request.
        $this->app->singleton(ChaosMonkey::class);

        $this->app->singleton(ProviderRegistry::class, fn ($app) => new ProviderRegistry($app, [
            Provider::Stripe->value => StripeProvider::class,
            Provider::PayPal->value => PayPalProvider::class,
        ]));

        $this->app->singleton(ExchangeRateProvider::class, fn () => match ((string) config('currency.driver')) {
            default => new OpenErApiRateProvider,
        });

        $this->app->singleton(WebhookProcessor::class, fn ($app) => new WebhookProcessor(
            handlers: [
                Provider::Stripe->value => $app->make(StripeWebhookHandler::class),
                Provider::PayPal->value => $app->make(PayPalWebhookHandler::class),
            ],
            audit: $app->make(PaymentAuditLogger::class),
        ));

        $this->app->singleton(ProviderSimulator::class);
    }

    public function boot(): void
    {
        // Registered once per process, so a web request and a Horizon worker
        // both talk to the same simulated provider.
        $this->app->make(ProviderSimulator::class)->register();
    }
}

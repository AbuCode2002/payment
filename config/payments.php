<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Money
    |--------------------------------------------------------------------------
    | Every amount in this application is an integer in the currency's minor
    | unit (cents, tiyn). Floats are never used for money — not in the DB, not
    | in the DTOs, not in the API payloads.
    */

    'base_currency' => env('PAYMENTS_BASE_CURRENCY', 'USD'),

    'supported_currencies' => ['USD', 'EUR', 'KZT'],

    'default_provider' => env('PAYMENTS_DEFAULT_PROVIDER', 'stripe'),

    /*
    |--------------------------------------------------------------------------
    | Idempotency
    |--------------------------------------------------------------------------
    | Keys are UUIDv5 derived from (namespace, order id, attempt number), so the
    | same logical charge attempt always produces the same key — even across
    | processes, retries and redeploys. See App\Payments\Services\IdempotencyKeys.
    */

    'idempotency_namespace' => env(
        'PAYMENTS_IDEMPOTENCY_NAMESPACE',
        '6f4b6612-7f2b-4b1e-9a3c-9c9d3b3f0a11'
    ),

    /*
    |--------------------------------------------------------------------------
    | Outgoing HTTP
    |--------------------------------------------------------------------------
    | `retries`/`backoff_ms` drive Http::retry() with exponential backoff, and
    | only for transport-level failures (connection refused, DNS, timeouts) and
    | 5xx/429 — never for a 4xx business decline, which is a final answer.
    */

    'http' => [
        'timeout' => (int) env('PAYMENTS_HTTP_TIMEOUT', 8),
        'connect_timeout' => (int) env('PAYMENTS_HTTP_CONNECT_TIMEOUT', 3),
        'retries' => (int) env('PAYMENTS_HTTP_RETRIES', 3),
        'backoff_ms' => (int) env('PAYMENTS_HTTP_BACKOFF_MS', 200),
        'backoff_multiplier' => 2,
        'backoff_jitter' => 0.25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queues
    |--------------------------------------------------------------------------
    */

    'queues' => [
        'webhooks' => env('PAYMENTS_QUEUE_WEBHOOKS', 'webhooks'),
        'reconciliation' => env('PAYMENTS_QUEUE_RECONCILIATION', 'reconciliation'),
        'default' => env('PAYMENTS_QUEUE_DEFAULT', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Status reconciliation after an ambiguous outcome
    |--------------------------------------------------------------------------
    | When a charge times out we do NOT retry the charge. We schedule a status
    | probe instead, with a widening backoff, because the provider may have
    | taken the money even though we never saw the response.
    */

    'reconciliation' => [
        'probe_delays' => [5, 30, 120, 600, 1800],
        'stale_after_minutes' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Local provider simulator
    |--------------------------------------------------------------------------
    | Answers Stripe and PayPal HTTP calls locally so the whole system can be
    | driven without live credentials. The provider classes themselves still
    | run for real — only the far end of the socket is replaced.
    |
    | Refuses to arm in production. See App\Sandbox\ProviderSimulator.
    */

    'simulator' => [
        'enabled' => (bool) env('PAYMENTS_SIMULATOR', false),
    ],

    /*
    | URL the app uses to call itself when the panel replays a webhook. Inside
    | Docker that is the nginx service, not the host-facing APP_URL.
    */
    'internal_url' => env('APP_INTERNAL_URL', env('APP_URL', 'http://localhost')),

];

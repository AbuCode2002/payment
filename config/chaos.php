<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Chaos switches — sandbox only
    |--------------------------------------------------------------------------
    | These deliberately break outgoing provider calls so the "request left, the
    | answer never came back" path can actually be exercised by hand instead of
    | only in tests. App\Chaos\ChaosMonkey refuses to arm itself when the app
    | environment is `production`.
    |
    | Probabilistic mode: set the rates below.
    | Deterministic mode: send `X-Chaos: timeout` (or `failure`, `latency`) with
    | the request that triggers the charge — far easier to demo.
    */

    'enabled' => (bool) env('CHAOS_ENABLED', false),

    'timeout_rate' => (float) env('CHAOS_TIMEOUT_RATE', 0.0),

    'failure_rate' => (float) env('CHAOS_FAILURE_RATE', 0.0),

    'latency_ms' => (int) env('CHAOS_LATENCY_MS', 0),

    /*
    | Allow a per-request override header. Handy for demos, must stay off in any
    | environment reachable from the internet.
    */
    'allow_header' => (bool) env('CHAOS_ALLOW_HEADER', true),

    'header' => 'X-Chaos',

];

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rate source
    |--------------------------------------------------------------------------
    | open.er-api.com is free, keyless and covers KZT. Rates are stored with the
    | date they were effective, and an order snapshots the rate it was priced
    | with — reports must never re-price history at today's rate.
    */

    'driver' => env('EXCHANGE_RATES_DRIVER', 'open_er_api'),

    'url' => env('EXCHANGE_RATES_URL', 'https://open.er-api.com/v6/latest'),

    'ttl_minutes' => (int) env('EXCHANGE_RATES_TTL_MINUTES', 360),

    /*
    | Rates are always stored as base -> quote where base is this currency.
    | Everything else is derived by cross-rate.
    */
    'rate_base' => env('PAYMENTS_BASE_CURRENCY', 'USD'),

    /*
    | Scale used when storing rates (decimal(20, 10) in the DB).
    */
    'rate_scale' => 10,

    /*
    | Seed definitions for the `currencies` table. `exponent` is the number of
    | decimal places, i.e. how many minor units make one major unit.
    */
    'definitions' => [
        'USD' => ['name' => 'US Dollar', 'exponent' => 2, 'symbol' => '$'],
        'EUR' => ['name' => 'Euro', 'exponent' => 2, 'symbol' => '€'],
        'KZT' => ['name' => 'Kazakhstani Tenge', 'exponent' => 2, 'symbol' => '₸'],
    ],

];

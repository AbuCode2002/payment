<?php

return [

    'stripe' => [
        'base_url' => env('STRIPE_BASE_URL', 'https://api.stripe.com'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Stripe signs `t=<timestamp>,v1=<hmac>`; reject anything older than
        // this to blunt replay attacks.
        'tolerance_seconds' => (int) env('STRIPE_TOLERANCE_SECONDS', 300),
        'api_version' => '2024-06-20',
    ],

    'paypal' => [
        'base_url' => env('PAYPAL_BASE_URL', 'https://api-m.sandbox.paypal.com'),
        'client_id' => env('PAYPAL_CLIENT_ID'),
        'client_secret' => env('PAYPAL_CLIENT_SECRET'),
        // Required to verify webhook signatures via /v1/notifications/verify-webhook-signature.
        'webhook_id' => env('PAYPAL_WEBHOOK_ID'),
    ],

];

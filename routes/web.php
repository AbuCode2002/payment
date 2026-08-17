<?php

use App\Http\Controllers\Webhooks\PayPalWebhookController;
use App\Http\Controllers\Webhooks\StripeWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'service' => 'Payment Reliability Sandbox',
    'docs' => 'See README.md',
    'health' => url('/up'),
    'horizon' => url('/horizon'),
]));

/*
|--------------------------------------------------------------------------
| Webhooks
|--------------------------------------------------------------------------
| Signature verification runs as middleware, so an unsigned or replayed
| request is rejected with 400 before the controller — and therefore before
| anything is parsed, stored or queued.
*/
Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->middleware('webhook.stripe')
    ->name('webhooks.stripe');

Route::post('/webhooks/paypal', PayPalWebhookController::class)
    ->middleware('webhook.paypal')
    ->name('webhooks.paypal');

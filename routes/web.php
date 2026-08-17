<?php

use App\Http\Controllers\PanelAuthController;
use App\Http\Controllers\PanelController;
use App\Http\Controllers\Webhooks\PayPalWebhookController;
use App\Http\Controllers\Webhooks\StripeWebhookController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/panel');

/*
|--------------------------------------------------------------------------
| Operator panel
|--------------------------------------------------------------------------
| Drives the sandbox by hand through the same services the API uses. No
| authentication: this is a local sandbox, and adding a login would be the
| first thing to do before it is reachable from anywhere else.
*/
Route::prefix('panel')->name('panel.')->group(function () {
    Route::get('/login', [PanelAuthController::class, 'show'])->name('login');
    Route::post('/login', [PanelAuthController::class, 'store'])
        // Slows a password guess to a crawl; the constant-time compare in the
        // controller handles the rest.
        ->middleware('throttle:5,1')
        ->name('login.store');
    Route::post('/logout', [PanelAuthController::class, 'destroy'])->name('logout');
});

Route::prefix('panel')->name('panel.')->middleware('panel.auth')->controller(PanelController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/orders', 'storeOrder')->name('orders.store');
    Route::get('/orders/{order}', 'showOrder')->name('orders.show');
    Route::post('/orders/{order}/pay', 'pay')->name('pay');
    Route::post('/payments/{payment}/refund', 'refund')->name('refund');
    Route::post('/payments/{payment}/webhook', 'webhook')->name('webhook');
    Route::post('/payments/{payment}/probe', 'probe')->name('probe');
    Route::post('/scenario', 'scenario')->name('scenario');
    Route::post('/reconcile', 'reconcile')->name('reconcile');
    Route::post('/reset', 'reset')->name('reset');
});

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

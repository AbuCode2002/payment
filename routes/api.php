<?php

use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\ReportController;
use App\Http\Middleware\InjectChaosMode;
use Illuminate\Support\Facades\Route;

Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');

// InjectChaosMode lets a caller demand a specific failure for this one request
// (`X-Chaos: timeout`), which is how the ambiguous-outcome path is demonstrated
// by hand rather than only in tests.
Route::post('/orders/{order}/pay', [PaymentController::class, 'store'])
    ->middleware(InjectChaosMode::class)
    ->name('orders.pay');

Route::post('/payments/{payment}/refunds', [RefundController::class, 'store'])
    ->middleware(InjectChaosMode::class)
    ->name('payments.refunds.store');

Route::get('/reports/revenue', [ReportController::class, 'revenue'])->name('reports.revenue');

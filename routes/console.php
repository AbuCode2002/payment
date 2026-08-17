<?php

use App\Models\Payment;
use Illuminate\Support\Facades\Artisan;

Artisan::command('payments:status', function () {
    $this->table(
        ['Status', 'Payments'],
        Payment::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total, $status) => [$status, $total])
            ->values()
            ->all(),
    );
})->purpose('Show a quick breakdown of payments by status');

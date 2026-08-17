<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ExchangeRate;
use Illuminate\Database\Seeder;

/**
 * Fallback rates so a freshly cloned repo works offline. They are marked with
 * source `seed` and are superseded the moment `exchange-rates:refresh` runs.
 */
class ExchangeRateSeeder extends Seeder
{
    private const RATES = [
        'USD' => '1.0000000000',
        'EUR' => '0.9200000000',
        'KZT' => '478.5000000000',
    ];

    public function run(): void
    {
        $base = strtoupper((string) config('currency.rate_base', 'USD'));

        // Seed a fortnight of history so date-scoped reporting has something to
        // chew on and the "rate as of the order date" behaviour is visible.
        foreach (range(14, 0) as $daysAgo) {
            $date = now()->subDays($daysAgo)->toDateString();

            foreach (self::RATES as $quote => $rate) {
                ExchangeRate::updateOrCreate(
                    ['base_code' => $base, 'quote_code' => $quote, 'rate_date' => $date],
                    ['rate' => $rate, 'source' => 'seed', 'fetched_at' => now()],
                );
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        foreach ((array) config('currency.definitions') as $code => $definition) {
            Currency::updateOrCreate(
                ['code' => strtoupper((string) $code)],
                [
                    'name' => (string) $definition['name'],
                    'symbol' => $definition['symbol'] ?? null,
                    'exponent' => (int) $definition['exponent'],
                    'is_active' => true,
                ],
            );
        }
    }
}

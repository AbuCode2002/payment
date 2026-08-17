<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExchangeRate> */
class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    public function definition(): array
    {
        return [
            'base_code' => 'USD',
            'quote_code' => 'EUR',
            'rate' => '0.9200000000',
            'rate_date' => now()->toDateString(),
            'source' => 'factory',
            'fetched_at' => now(),
        ];
    }
}

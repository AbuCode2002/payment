<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->usesDatabase()) {
            $this->seedCurrencies();
        }
    }

    /**
     * Unit tests must not touch the database at all: opening the in-memory
     * sqlite connection from a test that never migrates it leaves the
     * connection registered but empty, and every later test inherits the mess.
     */
    private function usesDatabase(): bool
    {
        $traits = array_flip(class_uses_recursive(static::class));

        return isset($traits[RefreshDatabase::class]) || isset($traits[DatabaseTruncation::class]);
    }

    /**
     * Currencies and a known rate table, so tests assert against fixed numbers
     * instead of whatever the FX API happens to return today.
     */
    protected function seedCurrencies(): void
    {
        foreach ((array) config('currency.definitions') as $code => $definition) {
            Currency::updateOrCreate(['code' => (string) $code], [
                'name' => (string) $definition['name'],
                'symbol' => $definition['symbol'] ?? null,
                'exponent' => (int) $definition['exponent'],
                'is_active' => true,
            ]);
        }

        foreach (['USD' => '1.0000000000', 'EUR' => '0.9200000000', 'KZT' => '478.5000000000'] as $quote => $rate) {
            ExchangeRate::updateOrCreate(
                ['base_code' => 'USD', 'quote_code' => $quote, 'rate_date' => now()->toDateString()],
                ['rate' => $rate, 'source' => 'test', 'fetched_at' => now()],
            );
        }
    }
}

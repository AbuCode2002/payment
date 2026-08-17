<?php

declare(strict_types=1);

namespace App\Currency\Contracts;

use Carbon\CarbonInterface;

interface ExchangeRateProvider
{
    /**
     * @return array{base: string, date: CarbonInterface, rates: array<string, string>}
     *                                                                                  rates are decimal strings: 1 base == rate quote
     */
    public function latest(string $base): array;
}

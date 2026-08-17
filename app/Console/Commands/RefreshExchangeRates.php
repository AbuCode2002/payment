<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Currency\ExchangeRateService;
use Illuminate\Console\Command;
use Throwable;

class RefreshExchangeRates extends Command
{
    protected $signature = 'exchange-rates:refresh';

    protected $description = 'Fetch today\'s FX rates and append them to the rate history.';

    public function handle(ExchangeRateService $rates): int
    {
        try {
            $stored = $rates->refresh();
        } catch (Throwable $e) {
            // Yesterday's rate is still on file and lookups fall back to it, so
            // a failed fetch degrades pricing accuracy rather than breaking it.
            $this->error('Could not refresh rates: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Stored {$stored} rates.");

        return self::SUCCESS;
    }
}

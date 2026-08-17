<?php

declare(strict_types=1);

namespace App\Currency\Exceptions;

use Carbon\CarbonInterface;
use RuntimeException;

class MissingExchangeRateException extends RuntimeException
{
    public static function for(string $from, string $to, CarbonInterface $date): self
    {
        return new self(sprintf(
            'No %s/%s exchange rate is known on or before %s. Run `php artisan exchange-rates:refresh` — pricing an order with a guessed rate is not an option.',
            $from,
            $to,
            $date->toDateString(),
        ));
    }
}

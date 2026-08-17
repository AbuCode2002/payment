<?php

declare(strict_types=1);

namespace App\Support\Casts;

use App\Support\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Casts a (amount column, currency column) pair into a Money value object.
 *
 * Usage: `'amount' => MoneyCast::class.':amount_minor,currency_code'`
 */
final class MoneyCast implements CastsAttributes
{
    public function __construct(
        private readonly string $amountColumn = 'amount_minor',
        private readonly string $currencyColumn = 'currency_code',
    ) {}

    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        $amount = $attributes[$this->amountColumn] ?? null;
        $currency = $attributes[$this->currencyColumn] ?? null;

        if ($amount === null || $currency === null) {
            return null;
        }

        return Money::of((int) $amount, (string) $currency);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$this->amountColumn => null, $this->currencyColumn => null];
        }

        if (! $value instanceof Money) {
            throw new InvalidArgumentException('Expected a '.Money::class.' instance.');
        }

        return [
            $this->amountColumn => $value->amount,
            $this->currencyColumn => $value->currency,
        ];
    }
}

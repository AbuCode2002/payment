<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An amount of money in *minor units* (cents, tiyn) plus its currency.
 *
 * There is no float anywhere in this class. Conversions go through bcmath and
 * round half-away-from-zero at the very last step, so 1 cent never evaporates
 * into 0.9999999 cents.
 */
final readonly class Money implements JsonSerializable, Stringable
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {
        if ($this->currency !== strtoupper($this->currency) || strlen($this->currency) !== 3) {
            throw new InvalidArgumentException("Currency must be a 3-letter uppercase code, got [{$this->currency}].");
        }
    }

    public static function of(int $amount, string $currency): self
    {
        return new self($amount, strtoupper($currency));
    }

    public static function zero(string $currency): self
    {
        return new self(0, strtoupper($currency));
    }

    /**
     * Parse a human-entered decimal string ("19.99") into minor units.
     * Accepts strings only — passing a float here would defeat the point.
     */
    public static function fromDecimal(string $decimal, string $currency): self
    {
        $currency = strtoupper($currency);
        $exponent = self::exponentFor($currency);

        if (! preg_match('/^-?\d+(\.\d+)?$/', trim($decimal))) {
            throw new InvalidArgumentException("[{$decimal}] is not a valid decimal amount.");
        }

        $shifted = bcmul(trim($decimal), bcpow('10', (string) $exponent, 0), 8);

        return new self((int) self::roundToInteger($shifted), $currency);
    }

    public static function exponentFor(string $currency): int
    {
        $definitions = (array) config('currency.definitions', []);

        return (int) ($definitions[strtoupper($currency)]['exponent'] ?? 2);
    }

    public function isSameCurrency(self $other): bool
    {
        return $this->currency === $other->currency;
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount + $other->amount, $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount - $other->amount, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function greaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amount > $other->amount;
    }

    public function equals(self $other): bool
    {
        return $this->isSameCurrency($other) && $this->amount === $other->amount;
    }

    /**
     * Convert using an explicit rate string (units of $currency per 1 unit of
     * $this->currency). The rate is always passed in — this object never looks
     * one up, because "which rate" is a business decision (rate at order time,
     * not rate at report time).
     */
    public function convertTo(string $currency, string $rate): self
    {
        $currency = strtoupper($currency);

        if ($currency === $this->currency) {
            return $this;
        }

        $sourceExponent = self::exponentFor($this->currency);
        $targetExponent = self::exponentFor($currency);

        // minor -> major -> convert -> target minor, all in one bc expression.
        $converted = bcmul((string) $this->amount, $rate, 12);
        $converted = bcmul($converted, bcpow('10', (string) ($targetExponent - $sourceExponent), 12), 12);

        return new self((int) self::roundToInteger($converted), $currency);
    }

    public function toDecimal(): string
    {
        $exponent = self::exponentFor($this->currency);

        if ($exponent === 0) {
            return (string) $this->amount;
        }

        return bcdiv((string) $this->amount, bcpow('10', (string) $exponent, 0), $exponent);
    }

    public function format(): string
    {
        return $this->toDecimal().' '.$this->currency;
    }

    /** @return array{amount_minor: int, currency: string, amount: string} */
    public function jsonSerialize(): array
    {
        return [
            'amount_minor' => $this->amount,
            'currency' => $this->currency,
            'amount' => $this->toDecimal(),
        ];
    }

    public function __toString(): string
    {
        return $this->format();
    }

    private function assertSameCurrency(self $other): void
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException(
                "Cannot combine {$this->currency} with {$other->currency}; convert explicitly first."
            );
        }
    }

    /** Round half away from zero, returning an integer-valued numeric string. */
    private static function roundToInteger(string $value): string
    {
        $half = bccomp($value, '0', 12) < 0 ? '-0.5' : '0.5';

        // bcadd with scale 0 truncates, so adding ±0.5 first gives half-up.
        return bcadd($value, $half, 0);
    }
}

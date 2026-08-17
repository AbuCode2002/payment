<?php

declare(strict_types=1);

namespace App\Currency;

use App\Currency\Contracts\ExchangeRateProvider;
use App\Currency\Exceptions\MissingExchangeRateException;
use App\Models\ExchangeRate;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Historical FX, not "current" FX.
 *
 * Every lookup takes a date and returns the rate that was effective *on or
 * before* it. Reporting last quarter's revenue must give the same number today
 * and next year; using a live rate would make historical figures drift every
 * time the tenge moves.
 *
 * All rates are stored against a single base currency (USD by default) and any
 * other pair is derived as a cross-rate, so one daily fetch covers everything.
 */
class ExchangeRateService
{
    private const SCALE = 12;

    public function __construct(private readonly ExchangeRateProvider $provider) {}

    /** @return int number of rates stored */
    public function refresh(): int
    {
        $base = strtoupper((string) config('currency.rate_base', 'USD'));
        $supported = array_map('strtoupper', (array) config('payments.supported_currencies', []));

        $payload = $this->provider->latest($base);
        $date = $payload['date']->toImmutable()->startOfDay();
        $stored = 0;

        foreach ($payload['rates'] as $quote => $rate) {
            if (! in_array($quote, $supported, true)) {
                continue;
            }

            ExchangeRate::updateOrCreate(
                ['base_code' => $base, 'quote_code' => $quote, 'rate_date' => $date->toDateString()],
                ['rate' => $rate, 'source' => (string) config('currency.driver'), 'fetched_at' => now()],
            );

            $stored++;
        }

        // The identity rate makes every code path below uniform: no special
        // case for "the base currency has no row".
        ExchangeRate::updateOrCreate(
            ['base_code' => $base, 'quote_code' => $base, 'rate_date' => $date->toDateString()],
            ['rate' => '1.0000000000', 'source' => 'identity', 'fetched_at' => now()],
        );

        Log::channel('payments')->info('exchange_rates.refreshed', [
            'base' => $base,
            'rate_date' => $date->toDateString(),
            'stored' => $stored + 1,
        ]);

        return $stored + 1;
    }

    /**
     * Rate to convert 1 unit of $from into $to, as it stood on $date.
     *
     * @throws MissingExchangeRateException
     */
    public function rate(string $from, string $to, CarbonInterface $date): string
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return '1';
        }

        $base = strtoupper((string) config('currency.rate_base', 'USD'));

        $fromRate = $from === $base ? '1' : $this->storedRate($base, $from, $date);
        $toRate = $to === $base ? '1' : $this->storedRate($base, $to, $date);

        // (base -> to) / (base -> from) == from -> to
        return bcdiv($toRate, $fromRate, self::SCALE);
    }

    public function convert(Money $money, string $to, CarbonInterface $date): Money
    {
        return $money->convertTo($to, $this->rate($money->currency, $to, $date));
    }

    /** The date of the rate actually used, for snapshotting onto an order. */
    public function effectiveDate(string $from, string $to, CarbonInterface $date): CarbonInterface
    {
        $base = strtoupper((string) config('currency.rate_base', 'USD'));

        $candidates = array_filter([
            strtoupper($from) === $base ? null : $this->rateRow($base, strtoupper($from), $date)?->rate_date,
            strtoupper($to) === $base ? null : $this->rateRow($base, strtoupper($to), $date)?->rate_date,
        ]);

        if ($candidates === []) {
            return $date;
        }

        // If the two legs came from different days, the older one bounds how
        // fresh the derived rate really is — report that, not the newer one.
        usort($candidates, fn (CarbonInterface $a, CarbonInterface $b) => $a <=> $b);

        return $candidates[0];
    }

    private function storedRate(string $base, string $quote, CarbonInterface $date): string
    {
        $row = $this->rateRow($base, $quote, $date);

        if ($row === null) {
            throw MissingExchangeRateException::for($base, $quote, $date);
        }

        return (string) $row->rate;
    }

    private function rateRow(string $base, string $quote, CarbonInterface $date): ?ExchangeRate
    {
        return ExchangeRate::query()
            ->pair($base, $quote)
            // "On or before": a Sunday order uses Friday's rate rather than
            // failing, which is how every finance department already works.
            ->whereDate('rate_date', '<=', $date->toDateString())
            ->orderByDesc('rate_date')
            ->first();
    }
}

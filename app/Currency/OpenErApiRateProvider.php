<?php

declare(strict_types=1);

namespace App\Currency;

use App\Currency\Contracts\ExchangeRateProvider;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * open.er-api.com — free, keyless, and it actually quotes KZT, which most of
 * the free ECB-backed feeds do not.
 *
 * Rates arrive as JSON floats. They are converted to strings immediately and
 * never touched as floats again: everything downstream is bcmath.
 */
class OpenErApiRateProvider implements ExchangeRateProvider
{
    public function latest(string $base): array
    {
        $base = strtoupper($base);

        $response = Http::timeout((int) config('payments.http.timeout', 8))
            ->retry(3, fn (int $attempt) => 200 * (2 ** ($attempt - 1)), throw: false)
            ->get(rtrim((string) config('currency.url'), '/').'/'.$base);

        if ($response->failed()) {
            throw new RuntimeException("Exchange rate provider returned HTTP {$response->status()}.");
        }

        $body = (array) $response->json();

        if (($body['result'] ?? '') !== 'success') {
            throw new RuntimeException('Exchange rate provider reported: '.(string) ($body['error-type'] ?? 'unknown error'));
        }

        $rates = [];

        foreach ((array) ($body['rates'] ?? []) as $code => $rate) {
            if (is_numeric($rate)) {
                // (string) on a float would give scientific notation for small
                // rates; sprintf pins it to a plain decimal bcmath can read.
                $rates[strtoupper((string) $code)] = sprintf('%.10F', (float) $rate);
            }
        }

        return [
            'base' => strtoupper((string) ($body['base_code'] ?? $base)),
            'date' => isset($body['time_last_update_unix'])
                ? Carbon::createFromTimestampUTC((int) $body['time_last_update_unix'])
                : Carbon::now(),
            'rates' => $rates,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Chaos;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Deliberately breaks outgoing provider calls so the nasty paths can be walked
 * by hand, not only asserted in tests.
 *
 * Two modes:
 *   probabilistic — CHAOS_ENABLED=true plus CHAOS_TIMEOUT_RATE / CHAOS_FAILURE_RATE
 *   deterministic — send `X-Chaos: timeout` with the request that triggers the
 *                   charge; useful for a demo where randomness is a liability
 *
 * Hard-refuses to arm itself in production.
 */
class ChaosMonkey
{
    public const MODE_TIMEOUT = 'timeout';

    public const MODE_FAILURE = 'failure';

    public const MODE_LATENCY = 'latency';

    /**
     * The nastiest one, and the reason this project exists: the request DOES
     * reach the provider and is processed, and only the response is lost. The
     * money moved; we just never found out.
     */
    public const MODE_LOST_RESPONSE = 'lost_response';

    /** @return list<string> */
    public static function modes(): array
    {
        return [self::MODE_TIMEOUT, self::MODE_FAILURE, self::MODE_LATENCY, self::MODE_LOST_RESPONSE];
    }

    private ?string $forcedMode = null;

    /** Set by ChaosHeaderMiddleware, and propagated into queued jobs. */
    public function force(?string $mode): void
    {
        $this->forcedMode = $mode;
    }

    public function forcedMode(): ?string
    {
        return $this->forcedMode;
    }

    public function isArmed(): bool
    {
        if (app()->environment('production')) {
            return false;
        }

        return (bool) config('chaos.enabled') || $this->forcedMode !== null;
    }

    /**
     * Called immediately before an outgoing provider request.
     *
     * @throws ConnectionException when it decides to break the call
     */
    public function beforeRequest(string $provider, string $operation): void
    {
        if (! $this->isArmed()) {
            return;
        }

        $mode = $this->forcedMode ?? $this->roll();

        if ($mode === null || $mode === self::MODE_LOST_RESPONSE) {
            // lost_response is applied on the way back, not on the way out.
            return;
        }

        Log::channel('payments')->warning('chaos.injected', [
            'provider' => $provider,
            'operation' => $operation,
            'mode' => $mode,
            'forced' => $this->forcedMode !== null,
        ]);

        match ($mode) {
            self::MODE_TIMEOUT => throw new ConnectionException(
                "cURL error 28: Operation timed out (chaos: forced timeout on {$provider}/{$operation})"
            ),
            self::MODE_FAILURE => throw new ConnectionException(
                "cURL error 7: Failed to connect (chaos: forced connection failure on {$provider}/{$operation})"
            ),
            self::MODE_LATENCY => usleep(max(0, (int) config('chaos.latency_ms')) * 1000),
            default => null,
        };
    }

    /**
     * Called after the provider answered but before we act on the answer.
     *
     * @throws ConnectionException when the response is "lost"
     */
    public function afterResponse(string $provider, string $operation): void
    {
        if (! $this->isArmed() || $this->forcedMode !== self::MODE_LOST_RESPONSE) {
            return;
        }

        Log::channel('payments')->warning('chaos.injected', [
            'provider' => $provider,
            'operation' => $operation,
            'mode' => self::MODE_LOST_RESPONSE,
            'note' => 'the provider processed this request; only the response was dropped',
        ]);

        throw new ConnectionException(
            "cURL error 28: Operation timed out (chaos: response dropped after {$provider}/{$operation} succeeded)"
        );
    }

    private function roll(): ?string
    {
        $timeoutRate = (float) config('chaos.timeout_rate', 0);
        $failureRate = (float) config('chaos.failure_rate', 0);
        $latencyMs = (int) config('chaos.latency_ms', 0);

        $roll = mt_rand(0, 9999) / 10000;

        if ($roll < $timeoutRate) {
            return self::MODE_TIMEOUT;
        }

        if ($roll < $timeoutRate + $failureRate) {
            return self::MODE_FAILURE;
        }

        return $latencyMs > 0 ? self::MODE_LATENCY : null;
    }
}

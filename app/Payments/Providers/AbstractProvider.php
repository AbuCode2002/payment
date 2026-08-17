<?php

declare(strict_types=1);

namespace App\Payments\Providers;

use App\Chaos\ChaosMonkey;
use App\Payments\Contracts\PaymentProviderInterface;
use App\Payments\Exceptions\ProviderAmbiguousException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class AbstractProvider implements PaymentProviderInterface
{
    public function __construct(protected readonly ChaosMonkey $chaos) {}

    /**
     * A client that retries with exponential backoff — but only for failures
     * that are actually worth retrying.
     */
    protected function http(): PendingRequest
    {
        /** @var array<string, mixed> $cfg */
        $cfg = config('payments.http');

        return Http::timeout((int) $cfg['timeout'])
            ->connectTimeout((int) $cfg['connect_timeout'])
            ->retry(
                times: max(1, (int) $cfg['retries']),
                sleepMilliseconds: fn (int $attempt) => $this->backoffMilliseconds($attempt),
                when: fn (Throwable $e) => $this->shouldRetry($e),
                // Never let the HTTP client decide our error semantics: we want
                // the raw response back so `charge()` can distinguish a card
                // decline (final) from a 503 (ambiguous).
                throw: false,
            );
    }

    /** Exponential backoff with jitter, so N retrying workers do not resonate. */
    protected function backoffMilliseconds(int $attempt): int
    {
        /** @var array<string, mixed> $cfg */
        $cfg = config('payments.http');

        $base = (int) $cfg['backoff_ms'];
        $multiplier = (float) $cfg['backoff_multiplier'];
        $jitter = (float) $cfg['backoff_jitter'];

        $delay = $base * ($multiplier ** max(0, $attempt - 1));
        $spread = $delay * $jitter;

        return (int) max(0, $delay + mt_rand((int) -$spread, (int) $spread));
    }

    /**
     * Retry transport failures, 429 and 5xx. Never retry a 4xx: a declined card
     * or an invalid parameter is a final answer, and hammering it just burns
     * rate limit while the customer waits.
     */
    protected function shouldRetry(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    /**
     * Wraps every outgoing call: injects chaos, classifies failures and emits a
     * structured log line.
     *
     * @param  Closure(PendingRequest): Response  $callback
     *
     * @throws ProviderAmbiguousException
     */
    protected function send(string $operation, Closure $callback, array $logContext = []): Response
    {
        $provider = $this->name()->value;
        $startedAt = microtime(true);

        try {
            // Inside the try on purpose: injected chaos must travel the same
            // path as a real transport failure, or the test would be exercising
            // something the production code never sees.
            $this->chaos->beforeRequest($provider, $operation);

            $response = $callback($this->http());

            // The provider has already acted by this point. Dropping the answer
            // here reproduces the one failure that can actually cost a customer
            // money twice, which no amount of retrying would ever reveal.
            $this->chaos->afterResponse($provider, $operation);
        } catch (ConnectionException $e) {
            $durationMs = (int) ((microtime(true) - $startedAt) * 1000);

            Log::channel('payments')->error('provider.request.transport_failure', array_merge($logContext, [
                'provider' => $provider,
                'operation' => $operation,
                'duration_ms' => $durationMs,
                'error' => $e->getMessage(),
            ]));

            // Deliberately conservative: even "connection refused", which most
            // likely never reached the provider, is treated as ambiguous. The
            // cost of being wrong in the other direction is a double charge.
            throw str_contains(strtolower($e->getMessage()), 'timed out')
                ? ProviderAmbiguousException::timeout($this->name(), $operation, $e)
                : ProviderAmbiguousException::transport($this->name(), $operation, $e->getMessage(), $e);
        }

        $durationMs = (int) ((microtime(true) - $startedAt) * 1000);

        Log::channel('payments')->info('provider.request', array_merge($logContext, [
            'provider' => $provider,
            'operation' => $operation,
            'http_status' => $response->status(),
            'duration_ms' => $durationMs,
        ]));

        if ($response->status() === 429 || $response->serverError()) {
            throw ProviderAmbiguousException::serverError($this->name(), $operation, $response->status());
        }

        return $response;
    }
}

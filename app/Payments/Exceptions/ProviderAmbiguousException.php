<?php

declare(strict_types=1);

namespace App\Payments\Exceptions;

use App\Enums\Provider;
use Throwable;

/**
 * "The request left, the answer never came back."
 *
 * The single most dangerous state in a payment system: the provider may have
 * moved the money. Catching this must NEVER lead to a second charge — only to
 * a status probe under the same idempotency key.
 *
 * Every transport-level failure on a charge is funnelled here on purpose, even
 * a connection refusal that probably never reached the provider: a wasted probe
 * costs one API call, a wrong assumption costs the customer real money.
 */
class ProviderAmbiguousException extends ProviderException
{
    public static function timeout(Provider $provider, string $operation, ?Throwable $previous = null): self
    {
        return new self(
            $provider,
            "Timed out waiting for {$provider->value} during [{$operation}]; outcome unknown.",
            'timeout',
            ['operation' => $operation, 'reason' => 'timeout'],
            $previous,
        );
    }

    public static function transport(Provider $provider, string $operation, string $detail, ?Throwable $previous = null): self
    {
        return new self(
            $provider,
            "Transport failure talking to {$provider->value} during [{$operation}]: {$detail}",
            'transport',
            ['operation' => $operation, 'reason' => 'transport'],
            $previous,
        );
    }

    public static function serverError(Provider $provider, string $operation, int $status, ?Throwable $previous = null): self
    {
        return new self(
            $provider,
            "{$provider->value} returned HTTP {$status} for [{$operation}] after retries; outcome unknown.",
            'server_error',
            ['operation' => $operation, 'reason' => 'server_error', 'http_status' => $status],
            $previous,
        );
    }
}

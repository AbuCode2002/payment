<?php

declare(strict_types=1);

namespace App\Payments\Contracts;

use App\Enums\Provider;
use App\Payments\DTO\ChargeRequest;
use App\Payments\DTO\ChargeResult;
use App\Payments\DTO\PaymentStatusQuery;
use App\Payments\DTO\PaymentStatusResult;
use App\Payments\DTO\RefundRequest;
use App\Payments\DTO\RefundResult;
use App\Payments\Exceptions\ProviderAmbiguousException;
use App\Payments\Exceptions\ProviderException;

interface PaymentProviderInterface
{
    public function name(): Provider;

    /**
     * Take the money.
     *
     * A *declined* card is not an exception — it comes back as a ChargeResult
     * with a failed status, because it is a final answer from the provider.
     * Exceptions are reserved for "we do not know what happened".
     *
     * @throws ProviderAmbiguousException when the outcome is unknown (timeout,
     *                                    transport failure, provider 5xx). The
     *                                    caller must probe, never re-charge.
     * @throws ProviderException on protocol/authentication errors.
     */
    public function charge(ChargeRequest $request): ChargeResult;

    /** @throws ProviderException */
    public function refund(RefundRequest $request): RefundResult;

    /**
     * Ask the provider what actually happened to a charge.
     *
     * This is the recovery path for ambiguous outcomes, so it must work even
     * when we never learned the provider's id — implementations fall back to
     * replaying the original request under the same idempotency key, which
     * providers answer with the original result instead of charging again.
     *
     * @throws ProviderException
     */
    public function getStatus(PaymentStatusQuery $query): PaymentStatusResult;
}

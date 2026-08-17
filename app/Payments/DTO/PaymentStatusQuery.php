<?php

declare(strict_types=1);

namespace App\Payments\DTO;

final readonly class PaymentStatusQuery
{
    /**
     * @param  ?ChargeRequest  $originalRequest  the charge we are unsure about.
     *                                           Providers answer a replay of it
     *                                           under the same idempotency key
     *                                           with the original outcome, which
     *                                           is how we resolve a charge whose
     *                                           response we never received.
     */
    public function __construct(
        public string $idempotencyKey,
        public ?string $providerPaymentId = null,
        public ?ChargeRequest $originalRequest = null,
    ) {}
}

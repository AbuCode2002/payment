<?php

declare(strict_types=1);

namespace App\Payments\DTO;

use App\Enums\PaymentStatus;
use App\Support\Money;

final readonly class PaymentStatusResult
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public bool $found,
        public ?PaymentStatus $status = null,
        public ?string $providerPaymentId = null,
        public ?string $providerCaptureId = null,
        public ?string $providerStatus = null,
        public ?Money $amount = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public array $raw = [],
    ) {}

    /**
     * The provider has no record of this idempotency key: the request never
     * landed, so no money moved and a fresh attempt is safe.
     */
    public static function notFound(): self
    {
        return new self(found: false);
    }
}

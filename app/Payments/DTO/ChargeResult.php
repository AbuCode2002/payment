<?php

declare(strict_types=1);

namespace App\Payments\DTO;

use App\Enums\PaymentStatus;
use App\Support\Money;

final readonly class ChargeResult
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public PaymentStatus $status,
        public ?string $providerPaymentId,
        public ?string $providerCaptureId = null,
        public ?string $providerStatus = null,
        public ?Money $amount = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public array $raw = [],
    ) {}
}

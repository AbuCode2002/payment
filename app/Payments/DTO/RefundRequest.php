<?php

declare(strict_types=1);

namespace App\Payments\DTO;

use App\Support\Money;

final readonly class RefundRequest
{
    /** @param array<string, string> $metadata */
    public function __construct(
        public string $idempotencyKey,
        public Money $amount,
        public ?string $providerPaymentId,
        public ?string $providerCaptureId = null,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Payments\DTO;

use App\Enums\RefundStatus;
use App\Support\Money;

final readonly class RefundResult
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public RefundStatus $status,
        public ?string $providerRefundId,
        public ?string $providerStatus = null,
        public ?Money $amount = null,
        public ?string $failureMessage = null,
        public array $raw = [],
    ) {}
}

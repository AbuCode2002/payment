<?php

declare(strict_types=1);

namespace App\Payments\DTO;

use App\Enums\Provider;
use App\Support\Money;
use Carbon\CarbonInterface;

final readonly class ProviderTransaction
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public Provider $provider,
        public string $transactionId,
        public ?string $providerPaymentId,
        public Money $amount,
        public string $type,
        public string $status,
        public CarbonInterface $occurredAt,
        public array $raw = [],
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Payments\DTO;

use App\Support\Money;

final readonly class ChargeRequest
{
    /**
     * @param  string  $idempotencyKey  deterministic per (order, attempt); the
     *                                  same key must always describe the same
     *                                  money movement
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        public string $idempotencyKey,
        public Money $amount,
        public string $orderReference,
        public ?string $description = null,
        public ?string $customerEmail = null,
        public ?string $paymentMethodToken = null,
        public array $metadata = [],
    ) {}

    /** @return array<string, string> */
    public function metadataWithDefaults(): array
    {
        return array_merge($this->metadata, [
            'order_reference' => $this->orderReference,
            'idempotency_key' => $this->idempotencyKey,
        ]);
    }
}

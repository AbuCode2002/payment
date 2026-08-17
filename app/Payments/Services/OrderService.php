<?php

declare(strict_types=1);

namespace App\Payments\Services;

use App\Currency\ExchangeRateService;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(
        private readonly ExchangeRateService $rates,
        private readonly PaymentAuditLogger $audit,
    ) {}

    /**
     * Create an order and freeze the FX rate onto it.
     *
     * The snapshot is the whole point: the rate is resolved once, here, and
     * every later read — refunds, reports, reconciliation — uses the stored
     * value. Nothing downstream is allowed to look up "the rate" again.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function create(
        Money $amount,
        ?string $reference = null,
        ?string $customerEmail = null,
        array $metadata = [],
    ): Order {
        $baseCurrency = strtoupper((string) config('payments.base_currency'));
        $pricedAt = now();

        $rate = $this->rates->rate($amount->currency, $baseCurrency, $pricedAt);
        $baseAmount = $amount->convertTo($baseCurrency, $rate);

        $order = Order::create([
            'reference' => $reference ?? $this->generateReference(),
            'customer_email' => $customerEmail,
            'currency_code' => $amount->currency,
            'amount_minor' => $amount->amount,
            'base_currency_code' => $baseCurrency,
            'base_amount_minor' => $baseAmount->amount,
            'exchange_rate' => $rate,
            'exchange_rate_date' => $this->rates->effectiveDate($amount->currency, $baseCurrency, $pricedAt),
            'status' => OrderStatus::AwaitingPayment,
            'metadata' => $metadata,
        ]);

        $this->audit->record(
            action: 'order.created',
            order: $order,
            toStatus: $order->status->value,
            amountMinor: $order->amount_minor,
            currency: $order->currency_code,
            actor: 'api',
            context: [
                'base_amount_minor' => $order->base_amount_minor,
                'base_currency' => $baseCurrency,
                'exchange_rate' => $rate,
                'exchange_rate_date' => $order->exchange_rate_date->toDateString(),
            ],
        );

        return $order;
    }

    private function generateReference(): string
    {
        return 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(8));
    }
}

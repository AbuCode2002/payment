<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Payments\Services\OrderService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Minor units only. There is no endpoint anywhere in this app that
            // accepts a float amount.
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'size:3', Rule::in(config('payments.supported_currencies'))],
            'reference' => ['nullable', 'string', 'max:64', 'unique:orders,reference'],
            'customer_email' => ['nullable', 'email'],
            'metadata' => ['nullable', 'array'],
        ]);

        $order = $this->orders->create(
            amount: Money::of((int) $data['amount_minor'], (string) $data['currency']),
            reference: $data['reference'] ?? null,
            customerEmail: $data['customer_email'] ?? null,
            metadata: (array) ($data['metadata'] ?? []),
        );

        return response()->json($this->present($order), 201);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json($this->present($order->load(['payments', 'refunds', 'disputes'])));
    }

    /** @return array<string, mixed> */
    private function present(Order $order): array
    {
        return [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'status' => $order->status->value,
            'amount' => $order->money()->jsonSerialize(),
            'base_amount' => $order->baseMoney()->jsonSerialize(),
            'exchange_rate' => (string) $order->exchange_rate,
            'exchange_rate_date' => $order->exchange_rate_date->toDateString(),
            'paid_amount_minor' => $order->paid_amount_minor,
            'refunded_amount_minor' => $order->refunded_amount_minor,
            'payments' => $order->relationLoaded('payments')
                ? $order->payments->map(fn ($p) => [
                    'id' => $p->public_id,
                    'provider' => $p->provider->value,
                    'attempt' => $p->attempt,
                    'status' => $p->status->value,
                    'idempotency_key' => $p->idempotency_key,
                    'provider_payment_id' => $p->provider_payment_id,
                    'amount' => $p->money()->jsonSerialize(),
                    'ambiguous_since' => $p->ambiguous_at?->toIso8601String(),
                ])->all()
                : null,
            'refunds' => $order->relationLoaded('refunds')
                ? $order->refunds->map(fn ($r) => [
                    'id' => $r->public_id,
                    'status' => $r->status->value,
                    'amount' => $r->money()->jsonSerialize(),
                ])->all()
                : null,
            'disputes' => $order->relationLoaded('disputes')
                ? $order->disputes->map(fn ($d) => [
                    'id' => $d->public_id,
                    'status' => $d->status->value,
                    'reason' => $d->reason,
                    'amount' => $d->money()->jsonSerialize(),
                ])->all()
                : null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Provider;
use App\Models\Order;
use App\Payments\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * POST /api/orders/{order}/pay
     *
     * Safe to call twice. The second call returns the first call's payment
     * rather than starting a second charge — that is the entire point of the
     * double-click scenario this project is built around.
     */
    public function store(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['nullable', Rule::in(array_column(Provider::cases(), 'value'))],
            'payment_method_token' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $payment = $this->payments->pay(
            order: $order,
            provider: isset($data['provider']) ? Provider::from((string) $data['provider']) : null,
            options: [
                'payment_method_token' => $data['payment_method_token'] ?? null,
                'description' => $data['description'] ?? null,
            ],
        );

        return response()->json([
            'payment' => [
                'id' => $payment->public_id,
                'order' => $order->public_id,
                'provider' => $payment->provider->value,
                'attempt' => $payment->attempt,
                'status' => $payment->status->value,
                'idempotency_key' => $payment->idempotency_key,
                'provider_payment_id' => $payment->provider_payment_id,
                'amount' => $payment->money()->jsonSerialize(),
                'ambiguous_since' => $payment->ambiguous_at?->toIso8601String(),
                'failure' => $payment->failure_message,
            ],
            'order_status' => $order->refresh()->status->value,
        ], $payment->wasRecentlyCreated ? 201 : 200);
    }
}

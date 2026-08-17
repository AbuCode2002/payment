<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\Services\RefundService;
use App\Support\Money;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function __construct(private readonly RefundService $refunds) {}

    /** POST /api/payments/{payment}/refunds */
    public function store(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            // Omit for a full refund; supply less than the remaining balance
            // for a partial one.
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $refund = $this->refunds->refund(
                payment: $payment,
                amount: isset($data['amount_minor'])
                    // Always the payment's own currency — the service rejects
                    // anything else outright.
                    ? Money::of((int) $data['amount_minor'], $payment->currency_code)
                    : null,
                reason: $data['reason'] ?? null,
                requestKey: $data['idempotency_key'] ?? null,
            );
        } catch (DomainException $e) {
            return response()->json(['error' => 'refund_rejected', 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'refund' => [
                'id' => $refund->public_id,
                'payment' => $payment->public_id,
                'status' => $refund->status->value,
                'amount' => $refund->money()->jsonSerialize(),
                'provider_refund_id' => $refund->provider_refund_id,
                'idempotency_key' => $refund->idempotency_key,
            ],
            'order_status' => $payment->order->refresh()->status->value,
        ], 201);
    }
}

<?php

declare(strict_types=1);

namespace App\Payments\Services;

use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAuditLog;
use App\Models\Refund;
use App\Models\WebhookEvent;
use App\Support\CorrelationId;
use Illuminate\Support\Facades\Log;

/**
 * Writes the append-only incident record and mirrors it to the structured
 * `payments` log channel.
 *
 * Two sinks on purpose: the log is where you look during the incident (fast,
 * greppable, shipped off-box), the table is where you look afterwards (durable,
 * joinable, survives log rotation).
 */
class PaymentAuditLogger
{
    public function __construct(private readonly CorrelationId $correlationId) {}

    /** @param array<string, mixed> $context */
    public function record(
        string $action,
        ?Order $order = null,
        ?Payment $payment = null,
        ?Refund $refund = null,
        ?Dispute $dispute = null,
        ?WebhookEvent $event = null,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        ?int $amountMinor = null,
        ?string $currency = null,
        string $actor = 'system',
        array $context = [],
    ): PaymentAuditLog {
        $entry = PaymentAuditLog::create([
            'order_id' => $order?->id ?? $payment?->order_id ?? $refund?->order_id ?? $dispute?->order_id,
            'payment_id' => $payment?->id ?? $refund?->payment_id ?? $dispute?->payment_id,
            'refund_id' => $refund?->id,
            'dispute_id' => $dispute?->id,
            'webhook_event_id' => $event?->id,
            'provider' => $payment?->provider->value ?? $refund?->provider->value ?? $dispute?->provider->value ?? $event?->provider->value,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'amount_minor' => $amountMinor,
            'currency_code' => $currency,
            'actor' => $actor,
            'correlation_id' => $this->correlationId->get(),
            'context' => $context,
        ]);

        Log::channel('payments')->info($action, array_filter([
            'correlation_id' => $entry->correlation_id,
            'actor' => $actor,
            'order_id' => $order?->public_id ?? $payment?->order?->public_id,
            'order_reference' => $order?->reference,
            'payment_id' => $payment?->public_id,
            'refund_id' => $refund?->public_id,
            'dispute_id' => $dispute?->public_id,
            'provider' => $entry->provider,
            'provider_event_id' => $event?->provider_event_id,
            'event_type' => $event?->event_type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ] + $context, fn ($v) => $v !== null));

        return $entry;
    }
}

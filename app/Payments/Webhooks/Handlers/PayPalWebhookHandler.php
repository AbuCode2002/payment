<?php

declare(strict_types=1);

namespace App\Payments\Webhooks\Handlers;

use App\Enums\DisputeStatus;
use App\Enums\Provider;
use App\Enums\RefundStatus;
use App\Enums\WebhookEventStatus;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\WebhookEvent;
use App\Payments\Providers\PayPalProvider;
use App\Payments\Services\IdempotencyKeys;
use App\Payments\Services\PaymentAuditLogger;
use App\Payments\Services\PaymentStateMachine;
use App\Payments\Webhooks\WebhookEventHandler;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class PayPalWebhookHandler implements WebhookEventHandler
{
    public function __construct(
        private readonly PaymentStateMachine $states,
        private readonly PaymentAuditLogger $audit,
        private readonly PayPalProvider $provider,
    ) {}

    public function handle(WebhookEvent $event): WebhookEventStatus
    {
        $resource = (array) (((array) $event->payload)['resource'] ?? []);
        $occurredAt = $event->occurred_at ?? $event->received_at;

        return match ($event->event_type) {
            'CHECKOUT.ORDER.APPROVED',
            'CHECKOUT.ORDER.COMPLETED' => $this->handleOrder($event, $resource, $occurredAt),

            'PAYMENT.CAPTURE.COMPLETED',
            'PAYMENT.CAPTURE.PENDING',
            'PAYMENT.CAPTURE.DENIED' => $this->handleCapture($event, $resource, $occurredAt),

            'PAYMENT.CAPTURE.REFUNDED',
            'PAYMENT.CAPTURE.REVERSED' => $this->handleRefund($event, $resource, $occurredAt),

            'CUSTOMER.DISPUTE.CREATED',
            'CUSTOMER.DISPUTE.UPDATED',
            'CUSTOMER.DISPUTE.RESOLVED' => $this->handleDispute($event, $resource, $occurredAt),

            default => $this->ignore($event, 'event type not handled'),
        };
    }

    /** @param array<string, mixed> $order */
    private function handleOrder(WebhookEvent $event, array $order, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $unit = (array) (((array) ($order['purchase_units'] ?? []))[0] ?? []);

        $payment = $this->resolvePayment(
            customId: isset($unit['custom_id']) ? (string) $unit['custom_id'] : null,
            orderId: isset($order['id']) ? (string) $order['id'] : null,
            captureId: null,
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this PayPal order');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $applied = $this->states->applyPaymentStatus(
            payment: $payment,
            incoming: $this->provider->mapOrderStatus(strtoupper((string) ($order['status'] ?? ''))),
            occurredAt: $occurredAt,
            attributes: [
                'provider_payment_id' => isset($order['id']) ? (string) $order['id'] : null,
                'provider_status' => strtoupper((string) ($order['status'] ?? '')),
            ],
            actor: 'webhook:paypal',
            event: $event,
        );

        return $applied ? WebhookEventStatus::Processed : WebhookEventStatus::Superseded;
    }

    /** @param array<string, mixed> $capture */
    private function handleCapture(WebhookEvent $event, array $capture, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $orderId = (string) ($capture['supplementary_data']['related_ids']['order_id'] ?? '');

        $payment = $this->resolvePayment(
            customId: isset($capture['custom_id']) ? (string) $capture['custom_id'] : null,
            orderId: $orderId !== '' ? $orderId : null,
            captureId: isset($capture['id']) ? (string) $capture['id'] : null,
            invoiceId: isset($capture['invoice_id']) ? (string) $capture['invoice_id'] : null,
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this capture');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $status = $this->provider->mapCaptureStatus(strtoupper((string) ($capture['status'] ?? '')));

        $applied = $this->states->applyPaymentStatus(
            payment: $payment,
            incoming: $status,
            occurredAt: $occurredAt,
            attributes: [
                'provider_capture_id' => isset($capture['id']) ? (string) $capture['id'] : null,
                'provider_payment_id' => $orderId !== '' ? $orderId : null,
                'provider_status' => strtoupper((string) ($capture['status'] ?? '')),
                'failure_code' => $capture['status_details']['reason'] ?? null,
            ],
            actor: 'webhook:paypal',
            event: $event,
        );

        return $applied ? WebhookEventStatus::Processed : WebhookEventStatus::Superseded;
    }

    /** @param array<string, mixed> $resource */
    private function handleRefund(WebhookEvent $event, array $resource, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $refundId = (string) ($resource['id'] ?? '');
        $captureId = $this->captureIdFromLinks($resource);

        $payment = $this->resolvePayment(
            customId: isset($resource['custom_id']) ? (string) $resource['custom_id'] : null,
            orderId: null,
            captureId: $captureId,
            invoiceId: isset($resource['invoice_id']) ? (string) $resource['invoice_id'] : null,
        );

        if ($payment === null || $refundId === '') {
            return $this->ignore($event, 'no local payment matches this refund');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $amount = $this->parseAmount((array) ($resource['amount'] ?? []))
            ?? Money::of(0, $payment->currency_code);

        $refund = Refund::where('provider', Provider::PayPal->value)
            ->where('provider_refund_id', $refundId)
            ->first();

        if ($refund === null) {
            $refund = Refund::create([
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'provider' => Provider::PayPal,
                'idempotency_key' => IdempotencyKeys::forRefund($payment->public_id, 'external:'.$refundId),
                // Refunds are issued in the currency of the original capture,
                // whatever the catalogue is priced in today.
                'currency_code' => $amount->currency,
                'amount_minor' => $amount->amount,
                'status' => RefundStatus::Pending,
                'provider_refund_id' => $refundId,
            ]);

            $this->audit->record(
                action: 'refund.imported_from_provider',
                payment: $payment,
                refund: $refund,
                event: $event,
                amountMinor: $amount->amount,
                currency: $amount->currency,
                actor: 'webhook:paypal',
                context: ['reason' => 'refund was created outside this system'],
            );
        }

        $this->states->applyRefundStatus(
            refund: $refund,
            incoming: $this->provider->mapRefundStatus(strtoupper((string) ($resource['status'] ?? ''))),
            occurredAt: $occurredAt,
            attributes: [
                'provider_status' => strtoupper((string) ($resource['status'] ?? '')),
                'provider_payload' => $resource,
            ],
            actor: 'webhook:paypal',
            event: $event,
        );

        return WebhookEventStatus::Processed;
    }

    /** @param array<string, mixed> $resource */
    private function handleDispute(WebhookEvent $event, array $resource, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $transaction = (array) (((array) ($resource['disputed_transactions'] ?? []))[0] ?? []);
        $captureId = (string) ($transaction['seller_transaction_id'] ?? '');

        $payment = $this->resolvePayment(
            customId: isset($transaction['custom']) ? (string) $transaction['custom'] : null,
            orderId: null,
            captureId: $captureId !== '' ? $captureId : null,
            invoiceId: isset($transaction['invoice_number']) ? (string) $transaction['invoice_number'] : null,
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this dispute');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $amount = $this->parseAmount((array) ($resource['dispute_amount'] ?? []))
            ?? Money::of($payment->amount_minor, $payment->currency_code);

        $dispute = Dispute::firstOrCreate(
            [
                'provider' => Provider::PayPal->value,
                'provider_dispute_id' => (string) ($resource['dispute_id'] ?? ''),
            ],
            [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'currency_code' => $amount->currency,
                'amount_minor' => $amount->amount,
                'status' => DisputeStatus::NeedsResponse,
                'reason' => $resource['reason'] ?? null,
                'opened_at' => $occurredAt,
                'evidence_due_at' => isset($resource['seller_response_due_date'])
                    ? Carbon::parse((string) $resource['seller_response_due_date'])
                    : null,
            ],
        );

        if ($dispute->wasRecentlyCreated) {
            $this->audit->record(
                action: 'dispute.opened',
                payment: $payment,
                dispute: $dispute,
                event: $event,
                amountMinor: $dispute->amount_minor,
                currency: $amount->currency,
                actor: 'webhook:paypal',
                context: ['effect' => 'order moves to disputed; the money is contested'],
            );
        }

        $applied = $this->states->applyDisputeStatus(
            dispute: $dispute,
            incoming: $this->mapDisputeStatus(strtoupper((string) ($resource['status'] ?? '')), (array) ($resource['dispute_outcome'] ?? [])),
            occurredAt: $occurredAt,
            attributes: ['provider_payload' => $resource],
            actor: 'webhook:paypal',
            event: $event,
        );

        return $applied || $dispute->wasRecentlyCreated
            ? WebhookEventStatus::Processed
            : WebhookEventStatus::Superseded;
    }

    // ------------------------------------------------------------------

    private function resolvePayment(
        ?string $customId,
        ?string $orderId,
        ?string $captureId,
        ?string $invoiceId = null,
    ): ?Payment {
        $base = fn () => Payment::where('provider', Provider::PayPal->value);

        // custom_id carries our idempotency key — the most direct link back.
        if ($customId !== null && ($found = $base()->where('idempotency_key', $customId)->first())) {
            return $found;
        }

        if ($captureId !== null && ($found = $base()->where('provider_capture_id', $captureId)->first())) {
            return $found;
        }

        if ($orderId !== null && ($found = $base()->where('provider_payment_id', $orderId)->first())) {
            return $found;
        }

        if ($invoiceId !== null) {
            return $base()->whereHas('order', fn ($q) => $q->where('reference', $invoiceId))
                ->latest('id')
                ->first();
        }

        return null;
    }

    /** @param array<string, mixed> $resource */
    private function captureIdFromLinks(array $resource): ?string
    {
        foreach ((array) ($resource['links'] ?? []) as $link) {
            $link = (array) $link;

            if (($link['rel'] ?? '') === 'up' && isset($link['href'])) {
                $segments = explode('/', rtrim((string) $link['href'], '/'));

                return end($segments) ?: null;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $amount */
    private function parseAmount(array $amount): ?Money
    {
        if (! isset($amount['value'], $amount['currency_code'])) {
            return null;
        }

        return Money::fromDecimal((string) $amount['value'], (string) $amount['currency_code']);
    }

    /** @param array<string, mixed> $outcome */
    private function mapDisputeStatus(string $status, array $outcome): DisputeStatus
    {
        if ($status === 'RESOLVED') {
            return match (strtoupper((string) ($outcome['outcome_code'] ?? ''))) {
                'RESOLVED_BUYER_FAVOUR' => DisputeStatus::Lost,
                'RESOLVED_SELLER_FAVOUR' => DisputeStatus::Won,
                default => DisputeStatus::Closed,
            };
        }

        return match ($status) {
            'OPEN', 'WAITING_FOR_SELLER_RESPONSE' => DisputeStatus::NeedsResponse,
            'UNDER_REVIEW', 'WAITING_FOR_BUYER_RESPONSE' => DisputeStatus::UnderReview,
            default => DisputeStatus::NeedsResponse,
        };
    }

    private function ignore(WebhookEvent $event, string $reason): WebhookEventStatus
    {
        $this->audit->record(
            action: 'webhook.ignored',
            event: $event,
            actor: 'webhook:paypal',
            context: ['reason' => $reason, 'event_type' => $event->event_type],
        );

        return WebhookEventStatus::Ignored;
    }
}

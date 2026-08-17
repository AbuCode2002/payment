<?php

declare(strict_types=1);

namespace App\Payments\Webhooks\Handlers;

use App\Enums\DisputeStatus;
use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Enums\RefundStatus;
use App\Enums\WebhookEventStatus;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\WebhookEvent;
use App\Payments\Providers\StripeProvider;
use App\Payments\Services\IdempotencyKeys;
use App\Payments\Services\PaymentAuditLogger;
use App\Payments\Services\PaymentStateMachine;
use App\Payments\Webhooks\WebhookEventHandler;
use App\Support\Money;
use Carbon\CarbonInterface;

class StripeWebhookHandler implements WebhookEventHandler
{
    public function __construct(
        private readonly PaymentStateMachine $states,
        private readonly PaymentAuditLogger $audit,
        private readonly StripeProvider $provider,
    ) {}

    public function handle(WebhookEvent $event): WebhookEventStatus
    {
        $object = (array) (((array) $event->payload)['data']['object'] ?? []);
        $occurredAt = $event->occurred_at ?? $event->received_at;

        return match ($event->event_type) {
            'payment_intent.succeeded',
            'payment_intent.processing',
            'payment_intent.payment_failed',
            'payment_intent.canceled',
            'payment_intent.requires_action',
            'payment_intent.amount_capturable_updated' => $this->handlePaymentIntent($event, $object, $occurredAt),

            'charge.succeeded',
            'charge.failed' => $this->handleCharge($event, $object, $occurredAt),

            'charge.refunded' => $this->handleChargeRefunded($event, $object, $occurredAt),

            'refund.created',
            'refund.updated',
            'charge.refund.updated' => $this->handleRefundObject($event, $object, $occurredAt),

            'charge.dispute.created',
            'charge.dispute.updated',
            'charge.dispute.closed',
            'charge.dispute.funds_withdrawn',
            'charge.dispute.funds_reinstated' => $this->handleDispute($event, $object, $occurredAt),

            default => $this->ignore($event, 'event type not handled'),
        };
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $intent */
    private function handlePaymentIntent(WebhookEvent $event, array $intent, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $payment = $this->resolvePayment(
            paymentIntentId: isset($intent['id']) ? (string) $intent['id'] : null,
            chargeId: $this->latestChargeId($intent),
            metadata: (array) ($intent['metadata'] ?? []),
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this PaymentIntent');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $status = $this->provider->mapIntentStatus((string) ($intent['status'] ?? ''));
        $lastError = (array) ($intent['last_payment_error'] ?? []);

        $applied = $this->states->applyPaymentStatus(
            payment: $payment,
            incoming: $status,
            occurredAt: $occurredAt,
            attributes: [
                'provider_payment_id' => isset($intent['id']) ? (string) $intent['id'] : null,
                'provider_capture_id' => $this->latestChargeId($intent),
                'provider_status' => (string) ($intent['status'] ?? ''),
                'failure_code' => $lastError['code'] ?? null,
                'failure_message' => $lastError['message'] ?? null,
            ],
            actor: 'webhook:stripe',
            event: $event,
        );

        // Not an error: `payment_intent.succeeded` routinely lands before
        // `payment_intent.processing`. The later, lower-ranked event is simply
        // recorded and dropped.
        return $applied ? WebhookEventStatus::Processed : WebhookEventStatus::Superseded;
    }

    /** @param array<string, mixed> $charge */
    private function handleCharge(WebhookEvent $event, array $charge, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $payment = $this->resolvePayment(
            paymentIntentId: isset($charge['payment_intent']) ? (string) $charge['payment_intent'] : null,
            chargeId: isset($charge['id']) ? (string) $charge['id'] : null,
            metadata: (array) ($charge['metadata'] ?? []),
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this charge');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $status = ($charge['status'] ?? '') === 'succeeded' ? PaymentStatus::Succeeded : PaymentStatus::Failed;

        $applied = $this->states->applyPaymentStatus(
            payment: $payment,
            incoming: $status,
            occurredAt: $occurredAt,
            attributes: [
                'provider_capture_id' => isset($charge['id']) ? (string) $charge['id'] : null,
                'provider_status' => (string) ($charge['status'] ?? ''),
                'failure_code' => $charge['failure_code'] ?? null,
                'failure_message' => $charge['failure_message'] ?? null,
            ],
            actor: 'webhook:stripe',
            event: $event,
        );

        return $applied ? WebhookEventStatus::Processed : WebhookEventStatus::Superseded;
    }

    /** @param array<string, mixed> $charge */
    private function handleChargeRefunded(WebhookEvent $event, array $charge, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $payment = $this->resolvePayment(
            paymentIntentId: isset($charge['payment_intent']) ? (string) $charge['payment_intent'] : null,
            chargeId: isset($charge['id']) ? (string) $charge['id'] : null,
            metadata: (array) ($charge['metadata'] ?? []),
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this charge');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $refunds = (array) ($charge['refunds']['data'] ?? []);

        foreach ($refunds as $refund) {
            $this->applyRefund($event, $payment, (array) $refund, $occurredAt);
        }

        return WebhookEventStatus::Processed;
    }

    /** @param array<string, mixed> $refundObject */
    private function handleRefundObject(WebhookEvent $event, array $refundObject, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $payment = $this->resolvePayment(
            paymentIntentId: isset($refundObject['payment_intent']) ? (string) $refundObject['payment_intent'] : null,
            chargeId: isset($refundObject['charge']) ? (string) $refundObject['charge'] : null,
            metadata: (array) ($refundObject['metadata'] ?? []),
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this refund');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);
        $this->applyRefund($event, $payment, $refundObject, $occurredAt);

        return WebhookEventStatus::Processed;
    }

    /** @param array<string, mixed> $refundObject */
    private function applyRefund(WebhookEvent $event, Payment $payment, array $refundObject, CarbonInterface $occurredAt): void
    {
        $refundId = (string) ($refundObject['id'] ?? '');

        if ($refundId === '') {
            return;
        }

        $currency = strtoupper((string) ($refundObject['currency'] ?? $payment->currency_code));
        $amount = Money::of((int) ($refundObject['amount'] ?? 0), $currency);

        $refund = Refund::where('provider', Provider::Stripe->value)
            ->where('provider_refund_id', $refundId)
            ->first();

        if ($refund === null) {
            // A refund we did not initiate — someone clicked it in the Stripe
            // dashboard. It is still our money movement and must land in our
            // ledger, or reconciliation will report a phantom discrepancy.
            $refund = Refund::create([
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'provider' => Provider::Stripe,
                'idempotency_key' => IdempotencyKeys::forRefund($payment->public_id, 'external:'.$refundId),
                'currency_code' => $currency,
                'amount_minor' => $amount->amount,
                'status' => RefundStatus::Pending,
                'reason' => $refundObject['reason'] ?? null,
                'provider_refund_id' => $refundId,
            ]);

            $this->audit->record(
                action: 'refund.imported_from_provider',
                payment: $payment,
                refund: $refund,
                event: $event,
                amountMinor: $amount->amount,
                currency: $currency,
                actor: 'webhook:stripe',
                context: ['reason' => 'refund was created outside this system'],
            );
        }

        $this->states->applyRefundStatus(
            refund: $refund,
            incoming: $this->provider->mapRefundStatus((string) ($refundObject['status'] ?? '')),
            occurredAt: $occurredAt,
            attributes: [
                'provider_status' => (string) ($refundObject['status'] ?? ''),
                'failure_message' => $refundObject['failure_reason'] ?? null,
                'provider_payload' => $refundObject,
            ],
            actor: 'webhook:stripe',
            event: $event,
        );
    }

    /** @param array<string, mixed> $disputeObject */
    private function handleDispute(WebhookEvent $event, array $disputeObject, CarbonInterface $occurredAt): WebhookEventStatus
    {
        $payment = $this->resolvePayment(
            paymentIntentId: isset($disputeObject['payment_intent']) ? (string) $disputeObject['payment_intent'] : null,
            chargeId: isset($disputeObject['charge']) ? (string) $disputeObject['charge'] : null,
            metadata: (array) ($disputeObject['metadata'] ?? []),
        );

        if ($payment === null) {
            return $this->ignore($event, 'no local payment matches this dispute');
        }

        $event->update(['payment_id' => $payment->id, 'order_id' => $payment->order_id]);

        $disputeId = (string) ($disputeObject['id'] ?? '');
        $currency = strtoupper((string) ($disputeObject['currency'] ?? $payment->currency_code));
        $status = $this->mapDisputeStatus((string) ($disputeObject['status'] ?? ''));

        $dispute = Dispute::firstOrCreate(
            ['provider' => Provider::Stripe->value, 'provider_dispute_id' => $disputeId],
            [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'currency_code' => $currency,
                'amount_minor' => (int) ($disputeObject['amount'] ?? 0),
                'status' => DisputeStatus::NeedsResponse,
                'reason' => $disputeObject['reason'] ?? null,
                'opened_at' => $occurredAt,
                'evidence_due_at' => isset($disputeObject['evidence_details']['due_by'])
                    ? now()->setTimestamp((int) $disputeObject['evidence_details']['due_by'])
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
                currency: $currency,
                actor: 'webhook:stripe',
                context: [
                    'reason' => $dispute->reason,
                    // Worth stating plainly: the order stops being "paid" here.
                    'effect' => 'order moves to disputed; the money is contested',
                ],
            );
        }

        $applied = $this->states->applyDisputeStatus(
            dispute: $dispute,
            incoming: $status,
            occurredAt: $occurredAt,
            attributes: ['provider_payload' => $disputeObject],
            actor: 'webhook:stripe',
            event: $event,
        );

        return $applied || $dispute->wasRecentlyCreated
            ? WebhookEventStatus::Processed
            : WebhookEventStatus::Superseded;
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $metadata */
    private function resolvePayment(?string $paymentIntentId, ?string $chargeId, array $metadata): ?Payment
    {
        $query = Payment::where('provider', Provider::Stripe->value);

        if ($paymentIntentId !== null) {
            $found = (clone $query)->where('provider_payment_id', $paymentIntentId)->first();

            if ($found !== null) {
                return $found;
            }
        }

        if ($chargeId !== null) {
            $found = (clone $query)->where('provider_capture_id', $chargeId)->first();

            if ($found !== null) {
                return $found;
            }
        }

        // The last resort is also the most reliable one when a charge timed out
        // before we ever learned its id: we stamped our own idempotency key into
        // the PaymentIntent metadata precisely for this moment.
        $key = $metadata['idempotency_key'] ?? null;

        return $key !== null
            ? (clone $query)->where('idempotency_key', (string) $key)->first()
            : null;
    }

    /** @param array<string, mixed> $intent */
    private function latestChargeId(array $intent): ?string
    {
        $latest = $intent['latest_charge'] ?? null;

        if (is_string($latest)) {
            return $latest;
        }

        $charges = (array) ($intent['charges']['data'] ?? []);

        return isset($charges[0]['id']) ? (string) $charges[0]['id'] : null;
    }

    private function mapDisputeStatus(string $status): DisputeStatus
    {
        return match ($status) {
            'warning_needs_response' => DisputeStatus::WarningNeedsResponse,
            'warning_under_review', 'under_review' => DisputeStatus::UnderReview,
            'needs_response' => DisputeStatus::NeedsResponse,
            'won' => DisputeStatus::Won,
            'lost' => DisputeStatus::Lost,
            'warning_closed', 'charge_refunded' => DisputeStatus::Closed,
            default => DisputeStatus::NeedsResponse,
        };
    }

    private function ignore(WebhookEvent $event, string $reason): WebhookEventStatus
    {
        $this->audit->record(
            action: 'webhook.ignored',
            event: $event,
            actor: 'webhook:stripe',
            context: ['reason' => $reason, 'event_type' => $event->event_type],
        );

        return WebhookEventStatus::Ignored;
    }
}

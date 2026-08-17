<?php

declare(strict_types=1);

namespace App\Payments\Services;

use App\Enums\DisputeStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\WebhookEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only place that changes payment, refund, dispute and order state.
 *
 * Two rules make it safe under concurrent, out-of-order webhook delivery:
 *
 *  1. Every transition runs inside a transaction that takes a row lock on the
 *     Order first and the child row second. Consistent lock ordering means two
 *     workers handling two events for the same order serialise instead of
 *     deadlocking — and no provider HTTP call is ever made while holding it.
 *
 *  2. State only moves forward in rank. `payment.succeeded` arriving before
 *     `payment.processing` is normal, not an error: the late `processing` event
 *     is recorded as superseded and changes nothing. Ties are broken by the
 *     provider's own timestamp, never by our received_at.
 *
 * Order status is *derived* from the durable facts (payments, refunds,
 * disputes) rather than accumulated from events, so no missed or duplicated
 * event can leave an order in a status its own rows do not justify.
 */
class PaymentStateMachine
{
    public function __construct(private readonly PaymentAuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes  provider ids and payload to merge in
     * @return bool whether the transition was applied
     */
    public function applyPaymentStatus(
        Payment $payment,
        PaymentStatus $incoming,
        CarbonInterface $occurredAt,
        array $attributes = [],
        string $actor = 'system',
        ?WebhookEvent $event = null,
    ): bool {
        return DB::transaction(function () use ($payment, $incoming, $occurredAt, $attributes, $actor, $event): bool {
            $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            $current = $payment->status;

            if (! $this->shouldApply($current->rank(), $incoming->rank(), $current === $incoming, $occurredAt, $payment->last_event_at)) {
                $this->audit->record(
                    action: 'payment.event_superseded',
                    order: $order,
                    payment: $payment,
                    event: $event,
                    fromStatus: $current->value,
                    toStatus: $incoming->value,
                    actor: $actor,
                    context: [
                        'reason' => 'incoming state is not newer than the state already recorded',
                        'occurred_at' => $occurredAt->toIso8601String(),
                        'last_event_at' => $payment->last_event_at?->toIso8601String(),
                    ],
                );

                // Still worth absorbing ids we did not have before — a late
                // event can carry a capture id even when its status is stale.
                $this->mergeIdentifiers($payment, $attributes);

                return false;
            }

            $payment->fill(array_filter($attributes, fn ($v) => $v !== null));
            $payment->status = $incoming;
            $payment->last_event_at = $this->latest($payment->last_event_at, $occurredAt);
            $payment->last_event_rank = max($payment->last_event_rank, $incoming->rank());

            if ($incoming === PaymentStatus::Succeeded) {
                $payment->succeeded_at ??= $occurredAt;

                // Clear the failure text left over from an earlier attempt or
                // from an ambiguous outcome. A succeeded payment carrying
                // "timed out; outcome unknown" reads as a contradiction to
                // everyone who sees it afterwards.
                $payment->failure_code = $attributes['failure_code'] ?? null;
                $payment->failure_message = $attributes['failure_message'] ?? null;
            }

            if (in_array($incoming, [PaymentStatus::Failed, PaymentStatus::Canceled], true)) {
                $payment->failed_at ??= $occurredAt;
            }

            if ($incoming->isTerminal()) {
                // The outcome is known again; the payment is no longer ambiguous.
                $payment->ambiguous_at = null;
            }

            $payment->save();

            if ($current !== $incoming) {
                $this->audit->record(
                    action: 'payment.status_changed',
                    order: $order,
                    payment: $payment,
                    event: $event,
                    fromStatus: $current->value,
                    toStatus: $incoming->value,
                    amountMinor: $payment->amount_minor,
                    currency: $payment->currency_code,
                    actor: $actor,
                    context: ['occurred_at' => $occurredAt->toIso8601String()],
                );
            }

            $this->syncOrder($order, $actor, $event);

            return true;
        });
    }

    public function applyRefundStatus(
        Refund $refund,
        RefundStatus $incoming,
        CarbonInterface $occurredAt,
        array $attributes = [],
        string $actor = 'system',
        ?WebhookEvent $event = null,
    ): bool {
        return DB::transaction(function () use ($refund, $incoming, $occurredAt, $attributes, $actor, $event): bool {
            $order = Order::whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            $current = $refund->status;

            if (! $this->shouldApply($current->rank(), $incoming->rank(), $current === $incoming, $occurredAt, $refund->last_event_at)) {
                return false;
            }

            $refund->fill(array_filter($attributes, fn ($v) => $v !== null));
            $refund->status = $incoming;
            $refund->last_event_at = $this->latest($refund->last_event_at, $occurredAt);
            $refund->last_event_rank = max($refund->last_event_rank, $incoming->rank());

            if ($incoming === RefundStatus::Succeeded) {
                $refund->succeeded_at ??= $occurredAt;
            }

            if ($incoming === RefundStatus::Failed) {
                $refund->failed_at ??= $occurredAt;
            }

            $refund->save();

            if ($current !== $incoming) {
                $this->audit->record(
                    action: 'refund.status_changed',
                    order: $order,
                    refund: $refund,
                    event: $event,
                    fromStatus: $current->value,
                    toStatus: $incoming->value,
                    amountMinor: $refund->amount_minor,
                    currency: $refund->currency_code,
                    actor: $actor,
                );
            }

            $this->recomputePaymentRefundTotal($refund);
            $this->syncOrder($order, $actor, $event);

            return true;
        });
    }

    public function applyDisputeStatus(
        Dispute $dispute,
        DisputeStatus $incoming,
        CarbonInterface $occurredAt,
        array $attributes = [],
        string $actor = 'system',
        ?WebhookEvent $event = null,
    ): bool {
        return DB::transaction(function () use ($dispute, $incoming, $occurredAt, $attributes, $actor, $event): bool {
            $order = Order::whereKey($dispute->order_id)->lockForUpdate()->firstOrFail();
            $dispute = Dispute::whereKey($dispute->id)->lockForUpdate()->firstOrFail();

            $current = $dispute->status;

            if (! $this->shouldApply($current->rank(), $incoming->rank(), $current === $incoming, $occurredAt, $dispute->last_event_at)) {
                return false;
            }

            $dispute->fill(array_filter($attributes, fn ($v) => $v !== null));
            $dispute->status = $incoming;
            $dispute->last_event_at = $this->latest($dispute->last_event_at, $occurredAt);
            $dispute->last_event_rank = max($dispute->last_event_rank, $incoming->rank());

            if ($incoming->isResolved()) {
                $dispute->resolved_at ??= $occurredAt;
            }

            $dispute->save();

            if ($current !== $incoming) {
                $this->audit->record(
                    action: 'dispute.status_changed',
                    order: $order,
                    dispute: $dispute,
                    event: $event,
                    fromStatus: $current->value,
                    toStatus: $incoming->value,
                    amountMinor: $dispute->amount_minor,
                    currency: $dispute->currency_code,
                    actor: $actor,
                );
            }

            $this->syncOrder($order, $actor, $event);

            return true;
        });
    }

    /**
     * Recompute the order from its rows. Called after every child change; safe
     * to call as often as you like, which is the point — it converges rather
     * than accumulating.
     */
    public function syncOrder(Order $order, string $actor = 'system', ?WebhookEvent $event = null): OrderStatus
    {
        $order->refresh();

        $paid = $order->payments()
            ->where('status', PaymentStatus::Succeeded->value)
            ->orderByDesc('succeeded_at')
            ->first();

        $refundedMinor = (int) $order->refunds()
            ->where('status', RefundStatus::Succeeded->value)
            ->sum('amount_minor');

        $disputes = $order->disputes()->get();
        $lostDispute = $disputes->firstWhere('status', DisputeStatus::Lost);
        $openDispute = $disputes->first(fn (Dispute $d) => ! $d->status->isResolved());

        $hasInFlight = $order->payments()
            ->whereIn('status', $this->inFlightStatuses())
            ->exists();

        $hasAnyPayment = $order->payments()->exists();
        $paidMinor = $paid?->amount_minor ?? 0;

        $status = match (true) {
            $lostDispute !== null => OrderStatus::ChargebackLost,
            $openDispute !== null => OrderStatus::Disputed,
            $paid !== null && $paidMinor > 0 && $refundedMinor >= $paidMinor => OrderStatus::Refunded,
            $paid !== null && $refundedMinor > 0 => OrderStatus::PartiallyRefunded,
            $paid !== null => OrderStatus::Paid,
            $hasInFlight => OrderStatus::AwaitingPayment,
            $hasAnyPayment => OrderStatus::Failed,
            default => $order->status,
        };

        $previous = $order->status;

        $order->paid_amount_minor = $paidMinor;
        $order->refunded_amount_minor = $refundedMinor;
        $order->status = $status;
        $order->save();

        if ($previous !== $status) {
            $this->audit->record(
                action: 'order.status_changed',
                order: $order,
                event: $event,
                fromStatus: $previous->value,
                toStatus: $status->value,
                amountMinor: $order->amount_minor,
                currency: $order->currency_code,
                actor: $actor,
                context: [
                    'paid_amount_minor' => $paidMinor,
                    'refunded_amount_minor' => $refundedMinor,
                    'derived_from' => 'payments/refunds/disputes',
                ],
            );
        }

        return $status;
    }

    // ------------------------------------------------------------------

    /**
     * Forward-only with a timestamp tie-break. This one method is what makes
     * out-of-order delivery a non-event.
     */
    private function shouldApply(
        int $currentRank,
        int $incomingRank,
        bool $sameStatus,
        CarbonInterface $occurredAt,
        ?CarbonInterface $lastEventAt,
    ): bool {
        if ($incomingRank < $currentRank) {
            return false;
        }

        if ($incomingRank === $currentRank && ! $sameStatus) {
            return $lastEventAt === null || $occurredAt->greaterThan($lastEventAt);
        }

        return true;
    }

    /** @param array<string, mixed> $attributes */
    private function mergeIdentifiers(Payment $payment, array $attributes): void
    {
        $identifiers = array_filter([
            'provider_payment_id' => $attributes['provider_payment_id'] ?? null,
            'provider_capture_id' => $attributes['provider_capture_id'] ?? null,
        ], fn ($v) => $v !== null);

        foreach ($identifiers as $column => $value) {
            if ($payment->{$column} === null) {
                $payment->{$column} = $value;
            }
        }

        if ($payment->isDirty()) {
            $payment->save();
        }
    }

    private function recomputePaymentRefundTotal(Refund $refund): void
    {
        $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->first();

        if ($payment === null) {
            return;
        }

        $payment->refunded_amount_minor = (int) Refund::query()
            ->where('payment_id', $payment->id)
            ->where('status', RefundStatus::Succeeded->value)
            ->sum('amount_minor');

        $payment->save();
    }

    private function latest(?CarbonInterface $a, CarbonInterface $b): CarbonInterface
    {
        return $a === null || $b->greaterThan($a) ? $b : $a;
    }

    /** @return list<string> */
    private function inFlightStatuses(): array
    {
        return array_values(array_map(
            fn (PaymentStatus $s) => $s->value,
            array_filter(PaymentStatus::cases(), fn (PaymentStatus $s) => $s->isInFlight()),
        ));
    }
}

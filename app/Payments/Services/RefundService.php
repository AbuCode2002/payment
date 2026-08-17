<?php

declare(strict_types=1);

namespace App\Payments\Services;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Payments\DTO\RefundRequest;
use App\Payments\Exceptions\ProviderAmbiguousException;
use App\Payments\Exceptions\ProviderException;
use App\Payments\Providers\ProviderRegistry;
use App\Support\Money;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefundService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly PaymentStateMachine $states,
        private readonly PaymentAuditLogger $audit,
    ) {}

    /**
     * Full or partial refund.
     *
     * @param  ?Money  $amount  null means "everything still refundable"
     * @param  ?string  $requestKey  caller-supplied idempotency discriminator, so
     *                               a retried "refund 5.00" stays one refund
     */
    public function refund(
        Payment $payment,
        ?Money $amount = null,
        ?string $reason = null,
        ?string $requestKey = null,
    ): Refund {
        [$refund, $isNew] = $this->reserveRefund($payment, $amount, $reason, $requestKey);

        if (! $isNew) {
            return $refund;
        }

        return $this->executeRefund($refund);
    }

    /** @return array{0: Refund, 1: bool} */
    private function reserveRefund(Payment $payment, ?Money $amount, ?string $reason, ?string $requestKey): array
    {
        return DB::transaction(function () use ($payment, $amount, $reason, $requestKey): array {
            $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== PaymentStatus::Succeeded) {
                throw new DomainException("Cannot refund a payment in status [{$payment->status->value}].");
            }

            $refundable = $payment->refundableMoney();
            $amount ??= $refundable;

            // A refund goes back through the same rails the money came in on,
            // in the currency it arrived in. Refunding a EUR charge in USD would
            // hand the customer an FX gain or loss they never agreed to.
            if ($amount->currency !== $payment->currency_code) {
                throw new DomainException(sprintf(
                    'Refunds must be issued in the currency of the original payment (%s), not %s.',
                    $payment->currency_code,
                    $amount->currency,
                ));
            }

            if (! $amount->isPositive()) {
                throw new DomainException('Refund amount must be positive.');
            }

            if ($amount->greaterThan($refundable)) {
                throw new DomainException(sprintf(
                    'Refund of %s exceeds the %s still refundable on this payment.',
                    $amount->format(),
                    $refundable->format(),
                ));
            }

            $publicId = (string) Str::uuid();
            $idempotencyKey = IdempotencyKeys::forRefund($payment->public_id, $requestKey ?? $publicId);

            $refund = Refund::firstOrCreate(
                ['provider' => $payment->provider->value, 'idempotency_key' => $idempotencyKey],
                [
                    'public_id' => $publicId,
                    'payment_id' => $payment->id,
                    'order_id' => $order->id,
                    'currency_code' => $amount->currency,
                    'amount_minor' => $amount->amount,
                    'status' => RefundStatus::Pending,
                    'reason' => $reason,
                ],
            );

            if (! $refund->wasRecentlyCreated) {
                $this->audit->record(
                    action: 'refund.deduplicated',
                    order: $order,
                    payment: $payment,
                    refund: $refund,
                    actor: 'api',
                    context: ['reason' => 'a refund already exists for this idempotency key'],
                );

                return [$refund, false];
            }

            $this->audit->record(
                action: 'refund.created',
                order: $order,
                payment: $payment,
                refund: $refund,
                toStatus: RefundStatus::Pending->value,
                amountMinor: $refund->amount_minor,
                currency: $refund->currency_code,
                actor: 'api',
                context: ['idempotency_key' => $idempotencyKey, 'partial' => ! $amount->equals($payment->money())],
            );

            return [$refund, true];
        });
    }

    private function executeRefund(Refund $refund): Refund
    {
        $payment = $refund->payment;
        $provider = $this->providers->get($refund->provider);

        try {
            $result = $provider->refund(new RefundRequest(
                idempotencyKey: $refund->idempotency_key,
                amount: $refund->money(),
                providerPaymentId: $payment->provider_payment_id,
                providerCaptureId: $payment->provider_capture_id,
                reason: $refund->reason,
                metadata: ['invoice_id' => $payment->order->reference],
            ));
        } catch (ProviderAmbiguousException $e) {
            // Same rule as charges: an unanswered refund is not a failed refund.
            // It stays pending and the provider's webhook (or reconciliation)
            // settles it. Retrying blindly could refund twice.
            $this->audit->record(
                action: 'refund.outcome_unknown',
                refund: $refund,
                payment: $payment,
                actor: 'api',
                context: ['detail' => $e->getMessage(), 'next_step' => 'await webhook or payments:reconcile'],
            );

            return $refund;
        } catch (ProviderException $e) {
            // Refused, not unanswered: close the refund so the amount goes back
            // into the refundable balance instead of being held by a row that
            // will never settle.
            $this->states->applyRefundStatus(
                refund: $refund,
                incoming: RefundStatus::Failed,
                occurredAt: now(),
                attributes: ['failure_message' => $e->getMessage()],
                actor: 'api',
            );

            return $refund->refresh();
        }

        $this->states->applyRefundStatus(
            refund: $refund,
            incoming: $result->status,
            occurredAt: now(),
            attributes: [
                'provider_refund_id' => $result->providerRefundId,
                'provider_status' => $result->providerStatus,
                'failure_message' => $result->failureMessage,
                'provider_payload' => $result->raw,
            ],
            actor: 'api',
        );

        return $refund->refresh();
    }
}

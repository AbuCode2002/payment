<?php

declare(strict_types=1);

namespace App\Payments\Services;

use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Jobs\ProbePaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\DTO\ChargeRequest;
use App\Payments\Exceptions\ProviderAmbiguousException;
use App\Payments\Exceptions\ProviderException;
use App\Payments\Providers\ProviderRegistry;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly PaymentStateMachine $states,
        private readonly PaymentAuditLogger $audit,
    ) {}

    /**
     * Charge an order.
     *
     * Split deliberately in two: a short locked transaction that *reserves* the
     * attempt, then the network call outside of it. Holding a row lock across
     * an 8-second HTTP call to Stripe would turn one slow provider into a
     * database-wide stall.
     *
     * @param  array<string, mixed>  $options  description, customer_email, payment_method_token, metadata
     */
    public function pay(Order $order, ?Provider $provider = null, array $options = []): Payment
    {
        [$payment, $isNewAttempt] = $this->reserveAttempt($order, $provider, $options);

        if (! $isNewAttempt) {
            // Somebody already started (or finished) this charge: the second
            // click gets the first click's payment, not a second charge.
            return $payment;
        }

        return $this->executeCharge($payment);
    }

    /**
     * @return array{0: Payment, 1: bool} the payment and whether we created it
     */
    private function reserveAttempt(Order $order, ?Provider $provider, array $options): array
    {
        $provider ??= Provider::from((string) config('payments.default_provider'));

        return DB::transaction(function () use ($order, $provider, $options): array {
            // Serialises concurrent "Pay" clicks for this order. Everything
            // below sees a consistent picture of the order's payments.
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($succeeded = $order->payments()->where('status', PaymentStatus::Succeeded->value)->first()) {
                $this->audit->record(
                    action: 'payment.charge_skipped',
                    order: $order,
                    payment: $succeeded,
                    actor: 'api',
                    context: ['reason' => 'order already paid'],
                );

                return [$succeeded, false];
            }

            if ($open = $order->openPayment()) {
                $this->audit->record(
                    action: 'payment.charge_deduplicated',
                    order: $order,
                    payment: $open,
                    actor: 'api',
                    context: [
                        'reason' => 'an attempt is already in flight',
                        'attempt' => $open->attempt,
                        'idempotency_key' => $open->idempotency_key,
                    ],
                );

                return [$open, false];
            }

            $attempt = ((int) $order->payments()->max('attempt')) + 1;
            $idempotencyKey = IdempotencyKeys::forCharge($order->public_id, $attempt);

            $chargeOptions = [
                'description' => $options['description'] ?? "Order {$order->reference}",
                'customer_email' => $options['customer_email'] ?? $order->customer_email,
                'payment_method_token' => $options['payment_method_token'] ?? null,
                'metadata' => (array) ($options['metadata'] ?? []),
            ];

            try {
                $payment = Payment::create([
                    'order_id' => $order->id,
                    'provider' => $provider,
                    'idempotency_key' => $idempotencyKey,
                    'attempt' => $attempt,
                    'status' => PaymentStatus::Pending,
                    'currency_code' => $order->currency_code,
                    'amount_minor' => $order->amount_minor,
                    'requested_at' => now(),
                    // Stored so an ambiguous outcome can be resolved by replaying
                    // the byte-identical request under the same key later, from a
                    // different process.
                    'provider_payload' => ['charge_request' => $chargeOptions],
                ]);
            } catch (UniqueConstraintViolationException) {
                // Two workers got here at once on a database that did not hold
                // the lock we asked for. The unique index is the real guarantee;
                // the lock is only an optimisation.
                $payment = Payment::where('provider', $provider->value)
                    ->where('idempotency_key', $idempotencyKey)
                    ->firstOrFail();

                $this->audit->record(
                    action: 'payment.charge_deduplicated',
                    order: $order,
                    payment: $payment,
                    actor: 'api',
                    context: ['reason' => 'unique constraint on (provider, idempotency_key)'],
                );

                return [$payment, false];
            }

            $this->audit->record(
                action: 'payment.created',
                order: $order,
                payment: $payment,
                toStatus: PaymentStatus::Pending->value,
                amountMinor: $payment->amount_minor,
                currency: $payment->currency_code,
                actor: 'api',
                context: ['attempt' => $attempt, 'idempotency_key' => $idempotencyKey],
            );

            $this->states->syncOrder($order, actor: 'api');

            return [$payment, true];
        });
    }

    private function executeCharge(Payment $payment): Payment
    {
        $provider = $this->providers->get($payment->provider);

        try {
            $result = $provider->charge($this->chargeRequestFor($payment));
        } catch (ProviderAmbiguousException $e) {
            return $this->markAmbiguous($payment, $e);
        } catch (ProviderException $e) {
            // A protocol or credentials error: the provider understood us and
            // refused. That is a final answer, so the attempt is closed rather
            // than left pending — a payment stuck in `pending` would block every
            // future attempt on this order forever.
            return $this->markRejected($payment, $e);
        }

        $this->states->applyPaymentStatus(
            payment: $payment,
            incoming: $result->status,
            occurredAt: now(),
            attributes: [
                'provider_payment_id' => $result->providerPaymentId,
                'provider_capture_id' => $result->providerCaptureId,
                'provider_status' => $result->providerStatus,
                'failure_code' => $result->failureCode,
                'failure_message' => $result->failureMessage,
                'provider_payload' => array_merge(
                    (array) $payment->provider_payload,
                    ['charge_response' => $result->raw],
                ),
            ],
            actor: 'api',
        );

        return $payment->refresh();
    }

    private function markRejected(Payment $payment, ProviderException $e): Payment
    {
        $this->states->applyPaymentStatus(
            payment: $payment,
            incoming: PaymentStatus::Failed,
            occurredAt: now(),
            attributes: [
                'failure_code' => $e->providerCode ?? 'provider_error',
                'failure_message' => $e->getMessage(),
            ],
            actor: 'api',
        );

        return $payment->refresh();
    }

    /**
     * The dangerous case: we asked for money and never heard back.
     *
     * We do not retry the charge — the provider may already have taken it. We
     * park the payment in an explicitly unknown state (which still blocks a
     * second attempt) and schedule a probe that asks the provider what really
     * happened.
     */
    private function markAmbiguous(Payment $payment, ProviderAmbiguousException $e): Payment
    {
        $payment->forceFill([
            'status' => PaymentStatus::Unknown,
            'ambiguous_at' => now(),
            'failure_code' => $e->providerCode,
            'failure_message' => $e->getMessage(),
        ])->save();

        $this->audit->record(
            action: 'payment.outcome_unknown',
            payment: $payment,
            fromStatus: PaymentStatus::Pending->value,
            toStatus: PaymentStatus::Unknown->value,
            amountMinor: $payment->amount_minor,
            currency: $payment->currency_code,
            actor: 'api',
            context: [
                'reason' => $e->providerCode,
                'detail' => $e->getMessage(),
                'next_step' => 'probe provider for the real status; do NOT re-charge',
            ],
        );

        ProbePaymentStatus::dispatch($payment->id, 1)
            ->delay(now()->addSeconds($this->probeDelay(1)))
            ->onQueue((string) config('payments.queues.reconciliation'));

        return $payment->refresh();
    }

    public function chargeRequestFor(Payment $payment): ChargeRequest
    {
        $stored = (array) (((array) $payment->provider_payload)['charge_request'] ?? []);

        return new ChargeRequest(
            idempotencyKey: $payment->idempotency_key,
            amount: Money::of($payment->amount_minor, $payment->currency_code),
            orderReference: $payment->order->reference,
            description: $stored['description'] ?? null,
            customerEmail: $stored['customer_email'] ?? null,
            paymentMethodToken: $stored['payment_method_token'] ?? null,
            metadata: (array) ($stored['metadata'] ?? []),
        );
    }

    public function probeDelay(int $probe): int
    {
        $delays = (array) config('payments.reconciliation.probe_delays', [30]);

        return (int) ($delays[$probe - 1] ?? end($delays));
    }

    public function maxProbes(): int
    {
        return count((array) config('payments.reconciliation.probe_delays', [30]));
    }
}

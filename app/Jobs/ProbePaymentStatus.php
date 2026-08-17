<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Payments\DTO\PaymentStatusQuery;
use App\Payments\Exceptions\ProviderAmbiguousException;
use App\Payments\Providers\ProviderRegistry;
use App\Payments\Services\PaymentAuditLogger;
use App\Payments\Services\PaymentService;
use App\Payments\Services\PaymentStateMachine;
use App\Support\CorrelationId;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Resolves an ambiguous charge by asking the provider what actually happened.
 *
 * This job is the reason a timeout never becomes a double charge: the recovery
 * path is "find out", not "try again". It re-uses the original idempotency key
 * throughout, so even the replay it performs cannot create a second charge.
 */
class ProbePaymentStatus implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $paymentId,
        public readonly int $probe = 1,
        public readonly ?string $correlationId = null,
    ) {}

    public function handle(
        ProviderRegistry $providers,
        PaymentStateMachine $states,
        PaymentAuditLogger $audit,
        PaymentService $payments,
        CorrelationId $correlation,
    ): void {
        if ($this->correlationId !== null) {
            $correlation->set($this->correlationId);
        }

        $payment = Payment::with('order')->find($this->paymentId);

        if ($payment === null || $payment->status->isTerminal()) {
            // A webhook may well have beaten us to it — that is a good outcome,
            // not a race we need to win.
            return;
        }

        $provider = $providers->get($payment->provider);

        try {
            $result = $provider->getStatus(new PaymentStatusQuery(
                idempotencyKey: $payment->idempotency_key,
                providerPaymentId: $payment->provider_payment_id,
                originalRequest: $payments->chargeRequestFor($payment),
            ));
        } catch (ProviderAmbiguousException $e) {
            // The provider is still unreachable. Back off and ask again; never
            // conclude anything from an unanswered question.
            $this->rescheduleOrGiveUp($payment, $payments, $audit, 'provider unreachable during probe: '.$e->getMessage());

            return;
        }

        $payment->forceFill([
            'probe_attempts' => $payment->probe_attempts + 1,
            'last_probed_at' => now(),
        ])->save();

        if (! $result->found) {
            // Nothing at the provider under our key. Most likely the request
            // never landed — but the search index also lags, so we only draw
            // that conclusion after exhausting the probe schedule.
            if ($this->probe < $payments->maxProbes()) {
                $this->rescheduleOrGiveUp($payment, $payments, $audit, 'no record at provider yet');

                return;
            }

            $states->applyPaymentStatus(
                payment: $payment,
                incoming: PaymentStatus::Failed,
                occurredAt: now(),
                attributes: [
                    'failure_code' => 'not_found_at_provider',
                    'failure_message' => 'The provider has no record of this idempotency key; the request never took effect.',
                ],
                actor: 'job:probe_payment_status',
            );

            $audit->record(
                action: 'payment.probe_concluded_no_charge',
                payment: $payment,
                actor: 'job:probe_payment_status',
                context: ['probe' => $this->probe, 'conclusion' => 'no money moved; a fresh attempt is safe'],
            );

            return;
        }

        $states->applyPaymentStatus(
            payment: $payment,
            incoming: $result->status ?? PaymentStatus::Unknown,
            occurredAt: now(),
            attributes: [
                'provider_payment_id' => $result->providerPaymentId,
                'provider_capture_id' => $result->providerCaptureId,
                'provider_status' => $result->providerStatus,
                'failure_code' => $result->failureCode,
                'failure_message' => $result->failureMessage,
                'provider_payload' => array_merge((array) $payment->provider_payload, ['probe_response' => $result->raw]),
            ],
            actor: 'job:probe_payment_status',
        );

        $audit->record(
            action: 'payment.probe_resolved',
            payment: $payment->refresh(),
            toStatus: $payment->status->value,
            actor: 'job:probe_payment_status',
            context: ['probe' => $this->probe, 'provider_status' => $result->providerStatus],
        );

        if (! $payment->status->isTerminal()) {
            $this->rescheduleOrGiveUp($payment, $payments, $audit, 'provider still reports a non-final state');
        }
    }

    private function rescheduleOrGiveUp(
        Payment $payment,
        PaymentService $payments,
        PaymentAuditLogger $audit,
        string $reason,
    ): void {
        $next = $this->probe + 1;

        if ($next > $payments->maxProbes()) {
            // Out of automatic options. The payment stays visibly ambiguous so
            // a human sees it — silently "resolving" it either way would be a
            // lie about where the customer's money is.
            $audit->record(
                action: 'payment.probe_exhausted',
                payment: $payment,
                actor: 'job:probe_payment_status',
                context: [
                    'reason' => $reason,
                    'probes' => $this->probe,
                    'next_step' => 'manual review — payments:reconcile will keep flagging this one',
                ],
            );

            return;
        }

        self::dispatch($payment->id, $next, $this->correlationId)
            ->delay(now()->addSeconds($payments->probeDelay($next)))
            ->onQueue((string) config('payments.queues.reconciliation'));

        $audit->record(
            action: 'payment.probe_rescheduled',
            payment: $payment,
            actor: 'job:probe_payment_status',
            context: ['reason' => $reason, 'next_probe' => $next, 'in_seconds' => $payments->probeDelay($next)],
        );
    }
}

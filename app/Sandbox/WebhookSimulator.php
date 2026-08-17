<?php

declare(strict_types=1);

namespace App\Sandbox;

use App\Enums\Provider;
use App\Models\Payment;
use App\Payments\Webhooks\StripeSignatureVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Builds a provider-shaped webhook for an existing payment, signs it and posts
 * it to our own endpoint over real HTTP.
 *
 * Going through the network rather than calling the handler directly is the
 * whole point: the signature middleware, the dedupe index and the queue hand-off
 * all run exactly as they do for a real delivery. A panel button that bypassed
 * them would prove nothing.
 */
class WebhookSimulator
{
    public function __construct(private readonly StripeSignatureVerifier $signer) {}

    /** @return array<string, array<string, string>> */
    public static function templates(): array
    {
        return [
            Provider::Stripe->value => [
                'payment_intent.succeeded' => 'payment_intent.succeeded — оплата прошла',
                'payment_intent.processing' => 'payment_intent.processing — в обработке',
                'payment_intent.payment_failed' => 'payment_intent.payment_failed — отказ',
                'charge.refunded' => 'charge.refunded — возврат 25% из дашборда',
                'charge.dispute.created' => 'charge.dispute.created — чарджбэк открыт',
                'charge.dispute.closed' => 'charge.dispute.closed — чарджбэк проигран',
            ],
            Provider::PayPal->value => [
                'PAYMENT.CAPTURE.COMPLETED' => 'PAYMENT.CAPTURE.COMPLETED — capture прошёл',
                'PAYMENT.CAPTURE.DENIED' => 'PAYMENT.CAPTURE.DENIED — capture отклонён',
                'CUSTOMER.DISPUTE.CREATED' => 'CUSTOMER.DISPUTE.CREATED — диспут открыт',
            ],
        ];
    }

    /**
     * @return array{status: int, body: string, event_id: string, url: string}
     */
    public function deliver(
        Payment $payment,
        string $template,
        bool $redeliver = false,
        bool $breakSignature = false,
        int $occurredOffsetSeconds = 0,
    ): array {
        $occurredAt = now()->addSeconds($occurredOffsetSeconds);

        // Re-using the previous event id is how a redelivery is modelled: same
        // id, same body, and the dedupe index has to make it inert.
        $cacheKey = 'simulator:last_event:'.$payment->id.':'.sha1($template);
        $eventId = $redeliver
            ? (string) Cache::get($cacheKey, $this->newEventId($payment->provider))
            : $this->newEventId($payment->provider);

        Cache::put($cacheKey, $eventId, now()->addHours(6));

        $payload = $payment->provider === Provider::Stripe
            ? $this->stripePayload($payment, $template, $eventId, $occurredAt->timestamp)
            : $this->paypalPayload($payment, $template, $eventId, $occurredAt->toIso8601ZuluString());

        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $url = rtrim((string) config('payments.internal_url'), '/')
            .'/webhooks/'.$payment->provider->value;

        $headers = $payment->provider === Provider::Stripe
            ? $this->stripeHeaders($body, $breakSignature)
            : $this->paypalHeaders($breakSignature);

        $response = Http::withHeaders($headers)
            ->withBody($body, 'application/json')
            ->timeout(15)
            ->post($url);

        return [
            'status' => $response->status(),
            'body' => $response->body(),
            'event_id' => $eventId,
            'url' => $url,
        ];
    }

    /** @return array<string, string> */
    private function stripeHeaders(string $body, bool $breakSignature): array
    {
        $secret = $breakSignature
            // Correct format, wrong key: exactly what a forged delivery looks like.
            ? 'whsec_not_the_configured_secret'
            : (string) config('services.stripe.webhook_secret');

        return [
            'Stripe-Signature' => $this->signer->sign($body, $secret),
            'User-Agent' => 'PaymentSandbox/panel',
        ];
    }

    /** @return array<string, string> */
    private function paypalHeaders(bool $breakSignature): array
    {
        if ($breakSignature) {
            // PayPal verification needs all five headers; dropping one is the
            // simplest unforgeable failure.
            return ['User-Agent' => 'PaymentSandbox/panel'];
        }

        return [
            'PayPal-Auth-Algo' => 'SHA256withRSA',
            'PayPal-Cert-Url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-sim',
            'PayPal-Transmission-Id' => (string) Str::uuid(),
            'PayPal-Transmission-Sig' => 'simulated-signature',
            'PayPal-Transmission-Time' => now()->toIso8601ZuluString(),
            'User-Agent' => 'PaymentSandbox/panel',
        ];
    }

    private function newEventId(Provider $provider): string
    {
        return $provider === Provider::Stripe
            ? 'evt_sim_'.Str::random(20)
            : 'WH-SIM-'.strtoupper(Str::random(16));
    }

    /** @return array<string, mixed> */
    private function stripePayload(Payment $payment, string $type, string $eventId, int $created): array
    {
        $intentId = $payment->provider_payment_id ?? 'pi_sim_unknown_'.$payment->id;
        $chargeId = $payment->provider_capture_id ?? 'ch_sim_unknown_'.$payment->id;
        $currency = strtolower($payment->currency_code);

        $intent = [
            'id' => $intentId,
            'object' => 'payment_intent',
            'amount' => $payment->amount_minor,
            'currency' => $currency,
            'latest_charge' => $chargeId,
            // Our own key travels in metadata, which is how an event finds its
            // payment when the charge timed out before we learned any ids.
            'metadata' => [
                'order_reference' => $payment->order->reference,
                'idempotency_key' => $payment->idempotency_key,
            ],
            'created' => $created,
        ];

        $object = match ($type) {
            'payment_intent.succeeded' => $intent + ['status' => 'succeeded'],
            'payment_intent.processing' => $intent + ['status' => 'processing'],
            'payment_intent.payment_failed' => $intent + [
                'status' => 'requires_payment_method',
                'last_payment_error' => [
                    'code' => 'card_declined',
                    'decline_code' => 'insufficient_funds',
                    'message' => 'Your card has insufficient funds.',
                ],
            ],
            'charge.refunded' => [
                'id' => $chargeId,
                'object' => 'charge',
                'amount' => $payment->amount_minor,
                'amount_refunded' => (int) round($payment->amount_minor * 0.25),
                'currency' => $currency,
                'payment_intent' => $intentId,
                'status' => 'succeeded',
                'refunds' => ['object' => 'list', 'data' => [[
                    'id' => 're_sim_'.substr(sha1($eventId), 0, 20),
                    'object' => 'refund',
                    'amount' => (int) round($payment->amount_minor * 0.25),
                    'charge' => $chargeId,
                    'currency' => $currency,
                    'payment_intent' => $intentId,
                    'reason' => 'requested_by_customer',
                    'status' => 'succeeded',
                ]]],
            ],
            'charge.dispute.created', 'charge.dispute.closed' => [
                'id' => 'dp_sim_'.substr(sha1((string) $payment->id), 0, 20),
                'object' => 'dispute',
                'amount' => $payment->amount_minor,
                'charge' => $chargeId,
                'currency' => $currency,
                'payment_intent' => $intentId,
                'reason' => 'fraudulent',
                'status' => $type === 'charge.dispute.closed' ? 'lost' : 'needs_response',
                'evidence_details' => ['due_by' => now()->addDays(14)->timestamp],
                'created' => $created,
            ],
            default => $intent + ['status' => 'succeeded'],
        };

        return [
            'id' => $eventId,
            'object' => 'event',
            'api_version' => (string) config('services.stripe.api_version'),
            'created' => $created,
            'livemode' => false,
            'type' => $type,
            'data' => ['object' => $object],
        ];
    }

    /** @return array<string, mixed> */
    private function paypalPayload(Payment $payment, string $type, string $eventId, string $createTime): array
    {
        $captureId = $payment->provider_capture_id ?? 'CAP-SIM-'.$payment->id;
        $amount = [
            'currency_code' => $payment->currency_code,
            'value' => $payment->money()->toDecimal(),
        ];

        $resource = match ($type) {
            'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED' => [
                'id' => $captureId,
                'status' => $type === 'PAYMENT.CAPTURE.DENIED' ? 'DECLINED' : 'COMPLETED',
                'amount' => $amount,
                'custom_id' => $payment->idempotency_key,
                'invoice_id' => $payment->order->reference,
                'supplementary_data' => [
                    'related_ids' => ['order_id' => $payment->provider_payment_id],
                ],
                'create_time' => $createTime,
            ],
            'CUSTOMER.DISPUTE.CREATED' => [
                'dispute_id' => 'PP-D-SIM-'.$payment->id,
                'create_time' => $createTime,
                'disputed_transactions' => [[
                    'seller_transaction_id' => $captureId,
                    'invoice_number' => $payment->order->reference,
                    'custom' => $payment->idempotency_key,
                ]],
                'reason' => 'MERCHANDISE_OR_SERVICE_NOT_RECEIVED',
                'status' => 'OPEN',
                'dispute_amount' => $amount,
                'seller_response_due_date' => now()->addDays(14)->toIso8601ZuluString(),
            ],
            default => [],
        };

        return [
            'id' => $eventId,
            'event_version' => '1.0',
            'create_time' => $createTime,
            'event_type' => $type,
            'resource' => $resource,
        ];
    }
}

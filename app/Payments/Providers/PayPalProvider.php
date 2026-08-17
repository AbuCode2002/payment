<?php

declare(strict_types=1);

namespace App\Payments\Providers;

use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Enums\RefundStatus;
use App\Payments\Contracts\ProvidesTransactionFeed;
use App\Payments\DTO\ChargeRequest;
use App\Payments\DTO\ChargeResult;
use App\Payments\DTO\PaymentStatusQuery;
use App\Payments\DTO\PaymentStatusResult;
use App\Payments\DTO\ProviderTransaction;
use App\Payments\DTO\RefundRequest;
use App\Payments\DTO\RefundResult;
use App\Payments\Exceptions\ProviderException;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;

/**
 * PayPal Orders v2.
 *
 * PayPal's idempotency mechanism is the `PayPal-Request-Id` header rather than
 * Stripe's `Idempotency-Key`, and its money amounts are decimal strings instead
 * of minor units. Both differences are absorbed here so the rest of the
 * application never has to know which provider it is dealing with.
 */
class PayPalProvider extends AbstractProvider implements ProvidesTransactionFeed
{
    public function name(): Provider
    {
        return Provider::PayPal;
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        // The checkout flow may already have produced an approved order; in
        // that case there is nothing to create, only money to capture.
        $existingOrderId = $request->metadata['paypal_order_id'] ?? null;

        if ($existingOrderId === null) {
            $response = $this->send('charge', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers($request->idempotencyKey))
                ->post($this->url('/v2/checkout/orders'), $this->orderPayload($request)),
                ['idempotency_key' => $request->idempotencyKey, 'order_reference' => $request->orderReference],
            );

            $body = (array) $response->json();

            if ($response->failed()) {
                return $this->failureFromBody($body, $request->amount, $response->status());
            }

            $order = $body;
        } else {
            $order = ['id' => (string) $existingOrderId, 'status' => 'APPROVED'];
        }

        $orderId = (string) ($order['id'] ?? '');
        $status = strtoupper((string) ($order['status'] ?? ''));

        if ($status === 'APPROVED') {
            return $this->capture($orderId, $request);
        }

        return new ChargeResult(
            status: $this->mapOrderStatus($status),
            providerPaymentId: $orderId !== '' ? $orderId : null,
            providerCaptureId: $this->captureIdFrom($order),
            providerStatus: $status,
            amount: $request->amount,
            raw: $order,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        if ($request->providerCaptureId === null) {
            throw new ProviderException(
                $this->name(),
                'PayPal refunds are issued against a capture id, which this payment does not have.',
                'missing_capture_id',
            );
        }

        $response = $this->send('refund', fn (PendingRequest $http) => $http
            ->withHeaders($this->headers($request->idempotencyKey))
            ->post($this->url("/v2/payments/captures/{$request->providerCaptureId}/refund"), array_filter([
                'amount' => $this->amountPayload($request->amount),
                'note_to_payer' => $request->reason,
                'invoice_id' => $request->metadata['invoice_id'] ?? null,
            ], fn ($v) => $v !== null)),
            ['idempotency_key' => $request->idempotencyKey, 'capture_id' => $request->providerCaptureId],
        );

        $body = (array) $response->json();

        if ($response->failed()) {
            return new RefundResult(
                status: RefundStatus::Failed,
                providerRefundId: null,
                providerStatus: (string) ($body['name'] ?? 'ERROR'),
                amount: $request->amount,
                failureMessage: (string) ($body['message'] ?? 'PayPal rejected the refund.'),
                raw: $body,
            );
        }

        return new RefundResult(
            status: $this->mapRefundStatus(strtoupper((string) ($body['status'] ?? ''))),
            providerRefundId: (string) ($body['id'] ?? ''),
            providerStatus: strtoupper((string) ($body['status'] ?? '')),
            amount: $this->parseAmount((array) ($body['amount'] ?? [])) ?? $request->amount,
            raw: $body,
        );
    }

    public function getStatus(PaymentStatusQuery $query): PaymentStatusResult
    {
        if ($query->providerPaymentId !== null) {
            $response = $this->send('get_status', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers())
                ->get($this->url('/v2/checkout/orders/'.$query->providerPaymentId)),
                ['paypal_order_id' => $query->providerPaymentId],
            );

            if ($response->status() === 404) {
                return PaymentStatusResult::notFound();
            }

            return $this->orderToStatusResult((array) $response->json());
        }

        // Same trick as Stripe: replaying under the original PayPal-Request-Id
        // returns the original order instead of creating a second one.
        if ($query->originalRequest !== null) {
            $response = $this->send('replay_charge', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers($query->idempotencyKey))
                ->post($this->url('/v2/checkout/orders'), $this->orderPayload($query->originalRequest)),
                ['idempotency_key' => $query->idempotencyKey, 'replay' => true],
            );

            $body = (array) $response->json();

            if ($response->successful()) {
                return $this->orderToStatusResult($body);
            }

            // DUPLICATE_INVOICE_ID means PayPal already has an order for this
            // invoice — the first attempt landed after all.
            if ($this->hasIssue($body, 'DUPLICATE_INVOICE_ID')) {
                return new PaymentStatusResult(
                    found: true,
                    status: PaymentStatus::Unknown,
                    providerStatus: 'DUPLICATE_INVOICE_ID',
                    raw: $body,
                );
            }
        }

        return PaymentStatusResult::notFound();
    }

    /** @return iterable<ProviderTransaction> */
    public function transactionsBetween(CarbonInterface $from, CarbonInterface $to): iterable
    {
        $page = 1;

        do {
            $response = $this->send('transaction_search', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers())
                ->get($this->url('/v1/reporting/transactions'), [
                    'start_date' => $from->toIso8601ZuluString(),
                    'end_date' => $to->toIso8601ZuluString(),
                    'fields' => 'transaction_info',
                    'page_size' => 100,
                    'page' => $page,
                ]),
            );

            if ($response->failed()) {
                throw new ProviderException(
                    $this->name(),
                    'Could not read the PayPal transaction feed: '.$response->body(),
                    context: ['http_status' => $response->status()],
                );
            }

            $body = (array) $response->json();

            foreach ((array) ($body['transaction_details'] ?? []) as $row) {
                $info = (array) (((array) $row)['transaction_info'] ?? []);
                $amount = $this->parseAmount((array) ($info['transaction_amount'] ?? []));

                if ($amount === null) {
                    continue;
                }

                yield new ProviderTransaction(
                    provider: $this->name(),
                    transactionId: (string) ($info['transaction_id'] ?? ''),
                    // We stamp the internal idempotency key into custom_field,
                    // which is what makes matching possible at all.
                    providerPaymentId: isset($info['paypal_reference_id']) ? (string) $info['paypal_reference_id'] : null,
                    amount: $amount,
                    type: (string) ($info['transaction_event_code'] ?? 'unknown'),
                    status: (string) ($info['transaction_status'] ?? 'unknown'),
                    occurredAt: Carbon::parse((string) ($info['transaction_initiation_date'] ?? 'now')),
                    raw: $info,
                );
            }

            $totalPages = (int) ($body['total_pages'] ?? 1);
            $page++;
        } while ($page <= $totalPages);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function capture(string $orderId, ChargeRequest $request): ChargeResult
    {
        $response = $this->send('capture', fn (PendingRequest $http) => $http
            ->withHeaders($this->headers($request->idempotencyKey.':capture'))
            ->post($this->url("/v2/checkout/orders/{$orderId}/capture"), (object) []),
            ['idempotency_key' => $request->idempotencyKey, 'paypal_order_id' => $orderId],
        );

        $body = (array) $response->json();

        if ($response->failed()) {
            return $this->failureFromBody($body, $request->amount, $response->status(), $orderId);
        }

        $capture = $this->firstCapture($body);
        $captureStatus = strtoupper((string) ($capture['status'] ?? ''));

        return new ChargeResult(
            status: $this->mapCaptureStatus($captureStatus),
            providerPaymentId: $orderId,
            providerCaptureId: isset($capture['id']) ? (string) $capture['id'] : null,
            providerStatus: $captureStatus !== '' ? $captureStatus : strtoupper((string) ($body['status'] ?? '')),
            amount: $this->parseAmount((array) ($capture['amount'] ?? [])) ?? $request->amount,
            failureCode: $captureStatus === 'DECLINED' ? (string) ($capture['status_details']['reason'] ?? 'DECLINED') : null,
            failureMessage: $captureStatus === 'DECLINED' ? 'PayPal declined the capture.' : null,
            raw: $body,
        );
    }

    /** @return array<string, mixed> */
    private function orderPayload(ChargeRequest $request): array
    {
        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [array_filter([
                'reference_id' => $request->orderReference,
                // Unique per merchant: PayPal itself rejects a second order with
                // the same invoice_id, giving us a server-side duplicate guard
                // on top of PayPal-Request-Id.
                'invoice_id' => $request->orderReference,
                'custom_id' => $request->idempotencyKey,
                'description' => $request->description,
                'amount' => $this->amountPayload($request->amount),
            ], fn ($v) => $v !== null)],
        ];

        if ($request->paymentMethodToken !== null) {
            $payload['payment_source'] = [
                'token' => ['id' => $request->paymentMethodToken, 'type' => 'PAYMENT_METHOD_TOKEN'],
            ];
        }

        return $payload;
    }

    /** @return array{currency_code: string, value: string} */
    private function amountPayload(Money $money): array
    {
        return [
            'currency_code' => $money->currency,
            // PayPal speaks decimal strings; Money does the conversion with
            // bcmath so nothing is lost on the way out or back.
            'value' => $money->toDecimal(),
        ];
    }

    /** @param array<string, mixed> $amount */
    private function parseAmount(array $amount): ?Money
    {
        if (! isset($amount['value'], $amount['currency_code'])) {
            return null;
        }

        return Money::fromDecimal((string) $amount['value'], (string) $amount['currency_code']);
    }

    /** @return array<string, string> */
    private function headers(?string $requestId = null): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->accessToken(),
            'Content-Type' => 'application/json',
            'Prefer' => 'return=representation',
        ];

        if ($requestId !== null) {
            $headers['PayPal-Request-Id'] = substr($requestId, 0, 108);
        }

        return $headers;
    }

    /** Exposed for the webhook verifier, which needs a token but not a charge. */
    public function publicAccessToken(): string
    {
        return $this->accessToken();
    }

    private function accessToken(): string
    {
        return Cache::remember('paypal:access_token', now()->addMinutes(25), function (): string {
            $response = $this->send('oauth_token', fn (PendingRequest $http) => $http
                ->withBasicAuth(
                    (string) config('services.paypal.client_id'),
                    (string) config('services.paypal.client_secret'),
                )
                ->asForm()
                ->post($this->url('/v1/oauth2/token'), ['grant_type' => 'client_credentials']),
            );

            if ($response->failed()) {
                throw new ProviderException(
                    $this->name(),
                    'PayPal refused the client credentials.',
                    'auth_failed',
                    ['http_status' => $response->status()],
                );
            }

            return (string) ((array) $response->json())['access_token'];
        });
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.paypal.base_url'), '/').$path;
    }

    /** @param array<string, mixed> $body */
    private function firstCapture(array $body): array
    {
        $units = (array) ($body['purchase_units'] ?? []);
        $captures = (array) (((array) ($units[0] ?? []))['payments']['captures'] ?? []);

        return (array) ($captures[0] ?? []);
    }

    /** @param array<string, mixed> $order */
    private function captureIdFrom(array $order): ?string
    {
        $capture = $this->firstCapture($order);

        return isset($capture['id']) ? (string) $capture['id'] : null;
    }

    /** @param array<string, mixed> $body */
    private function hasIssue(array $body, string $issue): bool
    {
        foreach ((array) ($body['details'] ?? []) as $detail) {
            if (strtoupper((string) (((array) $detail)['issue'] ?? '')) === $issue) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $body */
    private function failureFromBody(array $body, Money $amount, int $httpStatus, ?string $orderId = null): ChargeResult
    {
        $name = (string) ($body['name'] ?? 'ERROR');
        $issue = (string) (((array) (((array) ($body['details'] ?? []))[0] ?? []))['issue'] ?? $name);

        // 4xx here means PayPal made a decision, so this is a failed payment
        // rather than an unknown outcome (5xx never reaches this method — the
        // transport layer turns those into ProviderAmbiguousException).
        return new ChargeResult(
            status: PaymentStatus::Failed,
            providerPaymentId: $orderId,
            providerStatus: $name,
            amount: $amount,
            failureCode: $issue,
            failureMessage: (string) ($body['message'] ?? "PayPal rejected the request (HTTP {$httpStatus})."),
            raw: $body,
        );
    }

    /** @param array<string, mixed> $order */
    private function orderToStatusResult(array $order): PaymentStatusResult
    {
        if ($order === []) {
            return PaymentStatusResult::notFound();
        }

        $capture = $this->firstCapture($order);
        $captureStatus = strtoupper((string) ($capture['status'] ?? ''));
        $orderStatus = strtoupper((string) ($order['status'] ?? ''));

        return new PaymentStatusResult(
            found: true,
            status: $captureStatus !== ''
                ? $this->mapCaptureStatus($captureStatus)
                : $this->mapOrderStatus($orderStatus),
            providerPaymentId: isset($order['id']) ? (string) $order['id'] : null,
            providerCaptureId: isset($capture['id']) ? (string) $capture['id'] : null,
            providerStatus: $captureStatus !== '' ? $captureStatus : $orderStatus,
            amount: $this->parseAmount((array) ($capture['amount'] ?? [])),
            raw: $order,
        );
    }

    public function mapOrderStatus(string $status): PaymentStatus
    {
        return match ($status) {
            'COMPLETED' => PaymentStatus::Succeeded,
            'APPROVED' => PaymentStatus::Processing,
            'CREATED', 'PAYER_ACTION_REQUIRED' => PaymentStatus::RequiresAction,
            'VOIDED' => PaymentStatus::Canceled,
            default => PaymentStatus::Pending,
        };
    }

    public function mapCaptureStatus(string $status): PaymentStatus
    {
        return match ($status) {
            'COMPLETED' => PaymentStatus::Succeeded,
            'PENDING' => PaymentStatus::Processing,
            'DECLINED', 'FAILED' => PaymentStatus::Failed,
            'REFUNDED', 'PARTIALLY_REFUNDED' => PaymentStatus::Succeeded,
            default => PaymentStatus::Pending,
        };
    }

    public function mapRefundStatus(string $status): RefundStatus
    {
        return match ($status) {
            'COMPLETED' => RefundStatus::Succeeded,
            'FAILED' => RefundStatus::Failed,
            'CANCELLED' => RefundStatus::Canceled,
            default => RefundStatus::Pending,
        };
    }
}

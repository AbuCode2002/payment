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
use Illuminate\Http\Client\Response;

/**
 * Talks to the Stripe REST API directly rather than through stripe-php.
 *
 * That is a deliberate choice for this project: idempotency keys, retry policy,
 * timeouts and the replay-based recovery path are the subject matter here, and
 * wrapping them in an SDK would hide exactly the parts worth showing.
 */
class StripeProvider extends AbstractProvider implements ProvidesTransactionFeed
{
    public function name(): Provider
    {
        return Provider::Stripe;
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $response = $this->send('charge', fn (PendingRequest $http) => $http
            ->withHeaders($this->headers($request->idempotencyKey))
            ->asForm()
            ->post($this->url('/v1/payment_intents'), $this->chargePayload($request)),
            ['idempotency_key' => $request->idempotencyKey, 'order_reference' => $request->orderReference],
        );

        $body = (array) $response->json();

        // A declined card comes back as 402 with the PaymentIntent embedded in
        // the error. That is a final answer, not a failure to communicate.
        if ($response->failed()) {
            $error = (array) ($body['error'] ?? []);
            $intent = (array) ($error['payment_intent'] ?? []);

            if ($intent !== []) {
                return $this->intentToChargeResult($intent, $error);
            }

            throw new ProviderException(
                $this->name(),
                (string) ($error['message'] ?? 'Stripe rejected the charge request.'),
                (string) ($error['code'] ?? $error['type'] ?? 'unknown'),
                ['http_status' => $response->status(), 'body' => $body],
            );
        }

        return $this->intentToChargeResult($body);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $payload = array_filter([
            'payment_intent' => $request->providerPaymentId,
            'amount' => $request->amount->amount,
            'reason' => $this->mapRefundReason($request->reason),
            'metadata' => $request->metadata,
        ], fn ($v) => $v !== null && $v !== []);

        $response = $this->send('refund', fn (PendingRequest $http) => $http
            ->withHeaders($this->headers($request->idempotencyKey))
            ->asForm()
            ->post($this->url('/v1/refunds'), $payload),
            ['idempotency_key' => $request->idempotencyKey, 'payment_intent' => $request->providerPaymentId],
        );

        $body = (array) $response->json();

        if ($response->failed()) {
            $error = (array) ($body['error'] ?? []);

            return new RefundResult(
                status: RefundStatus::Failed,
                providerRefundId: null,
                providerStatus: (string) ($error['code'] ?? 'error'),
                amount: $request->amount,
                failureMessage: (string) ($error['message'] ?? 'Stripe rejected the refund.'),
                raw: $body,
            );
        }

        return new RefundResult(
            status: $this->mapRefundStatus((string) ($body['status'] ?? '')),
            providerRefundId: (string) ($body['id'] ?? ''),
            providerStatus: (string) ($body['status'] ?? ''),
            amount: Money::of((int) ($body['amount'] ?? $request->amount->amount), strtoupper((string) ($body['currency'] ?? $request->amount->currency))),
            failureMessage: isset($body['failure_reason']) ? (string) $body['failure_reason'] : null,
            raw: $body,
        );
    }

    public function getStatus(PaymentStatusQuery $query): PaymentStatusResult
    {
        // 1. We know the id — plain lookup, cheapest and most reliable.
        if ($query->providerPaymentId !== null) {
            $response = $this->send('get_status', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers())
                ->get($this->url('/v1/payment_intents/'.$query->providerPaymentId)),
                ['payment_intent' => $query->providerPaymentId],
            );

            if ($response->status() === 404) {
                return PaymentStatusResult::notFound();
            }

            return $this->intentToStatusResult((array) $response->json());
        }

        // 2. We never learned the id because the response was lost. Replaying
        //    the identical request under the same Idempotency-Key makes Stripe
        //    return the ORIGINAL result — it does not charge again. This is the
        //    documented recovery path, valid for 24h after the first call.
        if ($query->originalRequest !== null) {
            $response = $this->send('replay_charge', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers($query->idempotencyKey))
                ->asForm()
                ->post($this->url('/v1/payment_intents'), $this->chargePayload($query->originalRequest)),
                ['idempotency_key' => $query->idempotencyKey, 'replay' => true],
            );

            $body = (array) $response->json();
            $error = (array) ($body['error'] ?? []);

            if (($error['type'] ?? null) === 'idempotency_error') {
                // The key exists but with different parameters — proof the
                // original request DID reach Stripe. Fall through to search.
                return $this->searchByIdempotencyKey($query->idempotencyKey);
            }

            if (isset($error['payment_intent'])) {
                $result = $this->intentToChargeResult((array) $error['payment_intent'], $error);

                return new PaymentStatusResult(
                    found: true,
                    status: $result->status,
                    providerPaymentId: $result->providerPaymentId,
                    providerCaptureId: $result->providerCaptureId,
                    providerStatus: $result->providerStatus,
                    amount: $result->amount,
                    failureCode: $result->failureCode,
                    failureMessage: $result->failureMessage,
                    raw: $result->raw,
                );
            }

            if ($response->successful()) {
                return $this->intentToStatusResult($body);
            }
        }

        // 3. Last resort: search by the key we stamped into metadata.
        return $this->searchByIdempotencyKey($query->idempotencyKey);
    }

    /** @return iterable<ProviderTransaction> */
    public function transactionsBetween(CarbonInterface $from, CarbonInterface $to): iterable
    {
        $startingAfter = null;

        do {
            $response = $this->send('balance_transactions', fn (PendingRequest $http) => $http
                ->withHeaders($this->headers())
                ->get($this->url('/v1/balance_transactions'), array_filter([
                    'created' => ['gte' => $from->getTimestamp(), 'lte' => $to->getTimestamp()],
                    'limit' => 100,
                    'starting_after' => $startingAfter,
                ], fn ($v) => $v !== null)),
            );

            if ($response->failed()) {
                throw new ProviderException(
                    $this->name(),
                    'Could not read Stripe balance transactions: '.$response->body(),
                    context: ['http_status' => $response->status()],
                );
            }

            $body = (array) $response->json();
            $data = (array) ($body['data'] ?? []);

            foreach ($data as $row) {
                $row = (array) $row;
                $startingAfter = (string) ($row['id'] ?? '');

                yield new ProviderTransaction(
                    provider: $this->name(),
                    transactionId: (string) ($row['id'] ?? ''),
                    providerPaymentId: $this->sourceId($row),
                    amount: Money::of((int) ($row['amount'] ?? 0), strtoupper((string) ($row['currency'] ?? 'usd'))),
                    type: (string) ($row['type'] ?? 'unknown'),
                    status: (string) ($row['status'] ?? 'unknown'),
                    occurredAt: Carbon::createFromTimestampUTC((int) ($row['created'] ?? 0)),
                    raw: $row,
                );
            }

            $hasMore = (bool) ($body['has_more'] ?? false);
        } while ($hasMore && $data !== []);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function chargePayload(ChargeRequest $request): array
    {
        return array_filter([
            'amount' => $request->amount->amount,
            // Stripe expects lowercase ISO codes and integer minor units — the
            // same representation we store, so no conversion is needed.
            'currency' => strtolower($request->amount->currency),
            'confirm' => 'true',
            'payment_method' => $request->paymentMethodToken ?? 'pm_card_visa',
            'description' => $request->description,
            'receipt_email' => $request->customerEmail,
            'metadata' => $request->metadataWithDefaults(),
            'automatic_payment_methods' => ['enabled' => 'true', 'allow_redirects' => 'never'],
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, string> */
    private function headers(?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer '.(string) config('services.stripe.secret'),
            'Stripe-Version' => (string) config('services.stripe.api_version'),
        ];

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.stripe.base_url'), '/').$path;
    }

    private function searchByIdempotencyKey(string $key): PaymentStatusResult
    {
        $response = $this->send('search_payment_intents', fn (PendingRequest $http) => $http
            ->withHeaders($this->headers())
            ->get($this->url('/v1/payment_intents/search'), [
                'query' => sprintf('metadata["idempotency_key"]:"%s"', $key),
                'limit' => 1,
            ]),
            ['idempotency_key' => $key],
        );

        if ($response->failed()) {
            return PaymentStatusResult::notFound();
        }

        $data = (array) (((array) $response->json())['data'] ?? []);

        if ($data === []) {
            return PaymentStatusResult::notFound();
        }

        return $this->intentToStatusResult((array) $data[0]);
    }

    /**
     * @param  array<string, mixed>  $intent
     * @param  array<string, mixed>  $error
     */
    private function intentToChargeResult(array $intent, array $error = []): ChargeResult
    {
        $lastError = (array) ($intent['last_payment_error'] ?? $error);
        $status = $this->mapIntentStatus((string) ($intent['status'] ?? ''));

        return new ChargeResult(
            status: $status,
            providerPaymentId: isset($intent['id']) ? (string) $intent['id'] : null,
            providerCaptureId: $this->latestChargeId($intent),
            providerStatus: (string) ($intent['status'] ?? ''),
            amount: isset($intent['amount'])
                ? Money::of((int) $intent['amount'], strtoupper((string) ($intent['currency'] ?? 'usd')))
                : null,
            failureCode: $status === PaymentStatus::Failed ? (string) ($lastError['code'] ?? $lastError['decline_code'] ?? 'card_declined') : null,
            failureMessage: $status === PaymentStatus::Failed ? (string) ($lastError['message'] ?? 'Card was declined.') : null,
            raw: $intent,
        );
    }

    /** @param array<string, mixed> $intent */
    private function intentToStatusResult(array $intent): PaymentStatusResult
    {
        if ($intent === [] || isset($intent['error'])) {
            return PaymentStatusResult::notFound();
        }

        $result = $this->intentToChargeResult($intent);

        return new PaymentStatusResult(
            found: true,
            status: $result->status,
            providerPaymentId: $result->providerPaymentId,
            providerCaptureId: $result->providerCaptureId,
            providerStatus: $result->providerStatus,
            amount: $result->amount,
            failureCode: $result->failureCode,
            failureMessage: $result->failureMessage,
            raw: $intent,
        );
    }

    /** @param array<string, mixed> $intent */
    private function latestChargeId(array $intent): ?string
    {
        $latest = $intent['latest_charge'] ?? null;

        if (is_string($latest)) {
            return $latest;
        }

        if (is_array($latest) && isset($latest['id'])) {
            return (string) $latest['id'];
        }

        $charges = (array) ($intent['charges']['data'] ?? []);

        return isset($charges[0]['id']) ? (string) $charges[0]['id'] : null;
    }

    /** @param array<string, mixed> $row */
    private function sourceId(array $row): ?string
    {
        $source = $row['source'] ?? null;

        if (is_string($source)) {
            return $source;
        }

        return is_array($source) && isset($source['id']) ? (string) $source['id'] : null;
    }

    public function mapIntentStatus(string $status): PaymentStatus
    {
        return match ($status) {
            'succeeded' => PaymentStatus::Succeeded,
            'processing' => PaymentStatus::Processing,
            // Authorised but not captured: money is earmarked, not taken.
            'requires_capture' => PaymentStatus::Processing,
            'requires_action', 'requires_confirmation' => PaymentStatus::RequiresAction,
            'canceled' => PaymentStatus::Canceled,
            // Stripe's way of saying "the card we tried did not work".
            'requires_payment_method' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };
    }

    public function mapRefundStatus(string $status): RefundStatus
    {
        return match ($status) {
            'succeeded' => RefundStatus::Succeeded,
            'failed' => RefundStatus::Failed,
            'canceled' => RefundStatus::Canceled,
            default => RefundStatus::Pending,
        };
    }

    private function mapRefundReason(?string $reason): ?string
    {
        return match ($reason) {
            'duplicate', 'fraudulent', 'requested_by_customer' => $reason,
            null => null,
            default => 'requested_by_customer',
        };
    }
}

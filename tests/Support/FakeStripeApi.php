<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A Stripe stand-in that behaves the way Stripe actually behaves about
 * idempotency: a repeated Idempotency-Key returns the ORIGINAL PaymentIntent
 * and does not create a second one.
 *
 * `$intentsCreated` is the number that matters in the tests - it counts real
 * money movements, as opposed to the number of HTTP requests made.
 */
class FakeStripeApi
{
    public int $intentsCreated = 0;

    public int $refundsCreated = 0;

    /** @var array<string, array<string, mixed>> */
    public array $intentsByKey = [];

    /** @var array<string, array<string, mixed>> */
    public array $intentsById = [];

    /** @var list<array<string, mixed>> */
    public array $balanceTransactions = [];

    public function __construct(
        private string $intentStatus = 'succeeded',
    ) {}

    /**
     * Change what the next *new* intent comes back as.
     *
     * Rebinding a second FakeStripeApi would not work: Http::fake() merges stub
     * callbacks, so the first binding keeps winning.
     */
    public function respondWith(string $intentStatus): self
    {
        $this->intentStatus = $intentStatus;

        return $this;
    }

    public function bind(): self
    {
        // Order matters: the first matching pattern wins, so the specific
        // sub-paths have to come before the bare collection URL.
        Http::fake([
            '*/v1/payment_intents/search*' => fn (Request $request) => $this->search($request),
            '*/v1/payment_intents/pi_*' => fn (Request $request) => $this->retrieve($request),
            '*/v1/payment_intents' => fn (Request $request) => $this->createIntent($request),
            '*/v1/refunds' => fn (Request $request) => $this->createRefund($request),
            '*/v1/balance_transactions*' => fn () => Http::response([
                'object' => 'list',
                'data' => $this->balanceTransactions,
                'has_more' => false,
            ]),
        ]);

        return $this;
    }

    /**
     * Pretend the provider already processed a charge under this key without us
     * ever seeing the response - the "request left, answer never came back"
     * scenario. A later replay finds it and creates nothing new.
     */
    public function registerExistingCharge(
        string $idempotencyKey,
        int $amountMinor,
        string $currency = 'usd',
        string $status = 'succeeded',
    ): string {
        $id = 'pi_'.Str::random(24);

        $intent = [
            'id' => $id,
            'object' => 'payment_intent',
            'amount' => $amountMinor,
            'currency' => strtolower($currency),
            'status' => $status,
            'latest_charge' => 'ch_'.Str::random(24),
            'metadata' => ['idempotency_key' => $idempotencyKey],
            'created' => now()->timestamp,
        ];

        $this->intentsByKey[$idempotencyKey] = $intent;
        $this->intentsById[$id] = $intent;

        return $id;
    }

    private function createIntent(Request $request): PromiseInterface
    {
        $key = $request->header('Idempotency-Key')[0] ?? '';

        if ($key !== '' && isset($this->intentsByKey[$key])) {
            // Stripe replays the stored response. No second charge.
            return Http::response($this->intentsByKey[$key], 200);
        }

        $data = $request->data();
        $id = 'pi_'.Str::random(24);

        $intent = [
            'id' => $id,
            'object' => 'payment_intent',
            'amount' => (int) ($data['amount'] ?? 0),
            'currency' => (string) ($data['currency'] ?? 'usd'),
            'status' => $this->intentStatus,
            'latest_charge' => 'ch_'.Str::random(24),
            'metadata' => (array) ($data['metadata'] ?? []),
            'created' => now()->timestamp,
        ];

        if ($this->intentStatus === 'requires_payment_method') {
            $intent['last_payment_error'] = ['code' => 'card_declined', 'message' => 'Your card was declined.'];
        }

        $this->intentsCreated++;
        $this->intentsByKey[$key] = $intent;
        $this->intentsById[$id] = $intent;

        return Http::response($intent, 200);
    }

    private function retrieve(Request $request): PromiseInterface
    {
        $segments = explode('/', parse_url($request->url(), PHP_URL_PATH) ?: '');
        $id = end($segments);

        return isset($this->intentsById[$id])
            ? Http::response($this->intentsById[$id], 200)
            : Http::response(['error' => ['message' => 'No such payment_intent']], 404);
    }

    private function search(Request $request): PromiseInterface
    {
        preg_match('/idempotency_key"\]:"([^"]+)"/', urldecode($request->url()), $matches);
        $key = $matches[1] ?? '';

        return Http::response([
            'object' => 'search_result',
            'data' => isset($this->intentsByKey[$key]) ? [$this->intentsByKey[$key]] : [],
        ], 200);
    }

    private function createRefund(Request $request): PromiseInterface
    {
        $data = $request->data();
        $this->refundsCreated++;

        return Http::response([
            'id' => 're_'.Str::random(24),
            'object' => 'refund',
            'amount' => (int) ($data['amount'] ?? 0),
            'currency' => 'usd',
            'status' => 'succeeded',
            'payment_intent' => $data['payment_intent'] ?? null,
        ], 200);
    }
}

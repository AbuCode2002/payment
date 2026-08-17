<?php

declare(strict_types=1);

namespace App\Sandbox;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Stands in for the Stripe and PayPal APIs so the whole system can be driven
 * without live credentials.
 *
 * It intercepts at the HTTP boundary rather than swapping in a third "mock"
 * provider, which matters: StripeProvider and PayPalProvider run for real, with
 * their real idempotency headers, retry policy and status mapping. The only
 * thing replaced is the far end of the socket.
 *
 * State lives in the cache, not in memory, because the processes that need to
 * agree about it are different ones — the web request makes the charge, and the
 * Horizon worker running the status probe has to see the same charge.
 */
class ProviderSimulator
{
    public const SCENARIO_SUCCESS = 'success';

    public const SCENARIO_PROCESSING = 'processing';

    public const SCENARIO_REQUIRES_ACTION = 'requires_action';

    public const SCENARIO_DECLINE = 'decline';

    public const SCENARIO_SERVER_ERROR = 'server_error';

    private const TTL_HOURS = 24;

    /** @return array<string, string> */
    public static function scenarios(): array
    {
        return [
            self::SCENARIO_SUCCESS => 'Успешное списание',
            self::SCENARIO_PROCESSING => 'Платёж в обработке (async)',
            self::SCENARIO_REQUIRES_ACTION => 'Требуется 3-D Secure',
            self::SCENARIO_DECLINE => 'Отказ карты (402, ретраев не будет)',
            self::SCENARIO_SERVER_ERROR => 'Провайдер отдаёт 503 (ретраи, затем unknown)',
        ];
    }

    public function isEnabled(): bool
    {
        return (bool) config('payments.simulator.enabled') && ! app()->environment('production');
    }

    public function scenario(): string
    {
        return (string) Cache::get('simulator:scenario', self::SCENARIO_SUCCESS);
    }

    public function setScenario(string $scenario): void
    {
        if (! array_key_exists($scenario, self::scenarios())) {
            return;
        }

        Cache::put('simulator:scenario', $scenario, now()->addHours(self::TTL_HOURS));
    }

    /**
     * URLs that match nothing here are still executed for real, so enabling the
     * simulator does not cut the application off from the internet — the FX
     * feed and the panel's own loop-back webhook calls keep working.
     */
    public function register(): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        Http::fake([
            // --- Stripe. Specific paths first: `*` also matches slashes. ---
            '*/v1/payment_intents/search*' => fn (Request $r) => $this->stripeSearch($r),
            '*/v1/payment_intents/pi_*' => fn (Request $r) => $this->stripeRetrieve($r),
            '*/v1/payment_intents' => fn (Request $r) => $this->stripeCreateIntent($r),
            '*/v1/refunds' => fn (Request $r) => $this->stripeRefund($r),
            '*/v1/balance_transactions*' => fn () => $this->stripeBalanceTransactions(),

            // --- PayPal ---
            '*/v1/oauth2/token' => fn () => Http::response([
                'access_token' => 'simulated-token',
                'token_type' => 'Bearer',
                'expires_in' => 32400,
            ]),
            '*/v1/notifications/verify-webhook-signature' => fn () => Http::response([
                'verification_status' => 'SUCCESS',
            ]),
            '*/v2/checkout/orders/*/capture' => fn (Request $r) => $this->paypalCapture($r),
            '*/v2/checkout/orders/*' => fn (Request $r) => $this->paypalRetrieve($r),
            '*/v2/checkout/orders' => fn (Request $r) => $this->paypalCreateOrder($r),
            '*/v2/payments/captures/*/refund' => fn (Request $r) => $this->paypalRefund($r),
            '*/v1/reporting/transactions*' => fn () => Http::response([
                'transaction_details' => $this->settledTransactions('paypal'),
                'total_pages' => 1,
            ]),
        ]);
    }

    // ------------------------------------------------------------------
    // Stripe
    // ------------------------------------------------------------------

    private function stripeCreateIntent(Request $request): PromiseInterface
    {
        $key = $request->header('Idempotency-Key')[0] ?? '';

        // The heart of the simulation: a repeated key replays the original
        // answer instead of charging again, exactly as Stripe does.
        if ($key !== '' && ($stored = Cache::get($this->key('stripe', 'intent', $key))) !== null) {
            return Http::response($stored['body'], $stored['status']);
        }

        $scenario = $this->scenario();

        if ($scenario === self::SCENARIO_SERVER_ERROR) {
            // Not stored: every attempt fails, which is what drives the retry
            // policy and then the ambiguous-outcome path.
            return Http::response(['error' => ['message' => 'Simulated upstream failure.']], 503);
        }

        $data = $request->data();
        $amount = (int) ($data['amount'] ?? 0);
        $currency = (string) ($data['currency'] ?? 'usd');

        $intent = [
            'id' => 'pi_sim_'.Str::random(20),
            'object' => 'payment_intent',
            'amount' => $amount,
            'currency' => $currency,
            'status' => match ($scenario) {
                self::SCENARIO_PROCESSING => 'processing',
                self::SCENARIO_REQUIRES_ACTION => 'requires_action',
                self::SCENARIO_DECLINE => 'requires_payment_method',
                default => 'succeeded',
            },
            'latest_charge' => 'ch_sim_'.Str::random(20),
            'metadata' => (array) ($data['metadata'] ?? []),
            'created' => now()->timestamp,
        ];

        if ($scenario === self::SCENARIO_DECLINE) {
            $intent['last_payment_error'] = [
                'code' => 'card_declined',
                'decline_code' => 'insufficient_funds',
                'message' => 'Your card has insufficient funds.',
            ];

            $body = ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'payment_intent' => $intent]];
            $this->remember('stripe', $key, $intent, $body, 402);

            return Http::response($body, 402);
        }

        $this->remember('stripe', $key, $intent, $intent, 200);

        if ($intent['status'] === 'succeeded') {
            $this->settle('stripe', $intent['latest_charge'], $amount, strtoupper($currency), 'charge');
        }

        return Http::response($intent, 200);
    }

    private function stripeRetrieve(Request $request): PromiseInterface
    {
        $segments = explode('/', parse_url($request->url(), PHP_URL_PATH) ?: '');
        $intent = Cache::get($this->key('stripe', 'intent_by_id', (string) end($segments)));

        return $intent === null
            ? Http::response(['error' => ['message' => 'No such payment_intent']], 404)
            : Http::response($intent, 200);
    }

    private function stripeSearch(Request $request): PromiseInterface
    {
        preg_match('/idempotency_key"\]:"([^"]+)"/', urldecode($request->url()), $matches);
        $stored = Cache::get($this->key('stripe', 'intent', $matches[1] ?? ''));

        return Http::response([
            'object' => 'search_result',
            'data' => $stored === null ? [] : [$stored['intent']],
        ], 200);
    }

    private function stripeRefund(Request $request): PromiseInterface
    {
        $key = $request->header('Idempotency-Key')[0] ?? '';

        if ($key !== '' && ($stored = Cache::get($this->key('stripe', 'refund', $key))) !== null) {
            return Http::response($stored, 200);
        }

        $data = $request->data();

        $refund = [
            'id' => 're_sim_'.Str::random(20),
            'object' => 'refund',
            'amount' => (int) ($data['amount'] ?? 0),
            'currency' => 'usd',
            'status' => 'succeeded',
            'payment_intent' => $data['payment_intent'] ?? null,
        ];

        Cache::put($this->key('stripe', 'refund', $key), $refund, now()->addHours(self::TTL_HOURS));

        return Http::response($refund, 200);
    }

    private function stripeBalanceTransactions(): PromiseInterface
    {
        return Http::response([
            'object' => 'list',
            'data' => $this->settledTransactions('stripe'),
            'has_more' => false,
        ], 200);
    }

    // ------------------------------------------------------------------
    // PayPal
    // ------------------------------------------------------------------

    private function paypalCreateOrder(Request $request): PromiseInterface
    {
        $requestId = $request->header('PayPal-Request-Id')[0] ?? '';

        if ($requestId !== '' && ($stored = Cache::get($this->key('paypal', 'order', $requestId))) !== null) {
            return Http::response($stored['body'], $stored['status']);
        }

        $scenario = $this->scenario();

        if ($scenario === self::SCENARIO_SERVER_ERROR) {
            return Http::response(['name' => 'INTERNAL_SERVER_ERROR'], 503);
        }

        $data = $request->data();
        $unit = (array) (((array) ($data['purchase_units'] ?? []))[0] ?? []);

        $order = [
            'id' => strtoupper(Str::random(17)),
            'status' => match ($scenario) {
                self::SCENARIO_REQUIRES_ACTION => 'PAYER_ACTION_REQUIRED',
                self::SCENARIO_PROCESSING => 'CREATED',
                // APPROVED makes PayPalProvider go on to capture, which is the
                // path worth exercising.
                default => 'APPROVED',
            },
            'purchase_units' => [$unit],
        ];

        $this->rememberPaypal($requestId, 'order', $order, $order, 200);

        return Http::response($order, 200);
    }

    private function paypalCapture(Request $request): PromiseInterface
    {
        $requestId = $request->header('PayPal-Request-Id')[0] ?? '';

        if ($requestId !== '' && ($stored = Cache::get($this->key('paypal', 'capture', $requestId))) !== null) {
            return Http::response($stored['body'], $stored['status']);
        }

        $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
        preg_match('#/v2/checkout/orders/([^/]+)/capture#', $path, $matches);
        $orderId = $matches[1] ?? strtoupper(Str::random(17));

        $stored = Cache::get($this->key('paypal', 'order_by_id', $orderId));
        $unit = (array) (((array) ($stored['purchase_units'] ?? []))[0] ?? []);
        $amount = (array) ($unit['amount'] ?? ['currency_code' => 'USD', 'value' => '0.00']);

        $decline = $this->scenario() === self::SCENARIO_DECLINE;

        $capture = [
            'id' => strtoupper(Str::random(17)),
            'status' => $decline ? 'DECLINED' : 'COMPLETED',
            'amount' => $amount,
            'custom_id' => $unit['custom_id'] ?? null,
            'invoice_id' => $unit['invoice_id'] ?? null,
        ];

        if ($decline) {
            $capture['status_details'] = ['reason' => 'INSTRUMENT_DECLINED'];
        }

        $body = [
            'id' => $orderId,
            'status' => $decline ? 'VOIDED' : 'COMPLETED',
            'purchase_units' => [array_merge($unit, ['payments' => ['captures' => [$capture]]])],
        ];

        Cache::put($this->key('paypal', 'capture', $requestId), ['body' => $body, 'status' => 201], now()->addHours(self::TTL_HOURS));
        Cache::put($this->key('paypal', 'order_by_id', $orderId), $body, now()->addHours(self::TTL_HOURS));

        if (! $decline) {
            $this->settle(
                'paypal',
                (string) $capture['id'],
                (int) round(((float) ($amount['value'] ?? 0)) * 100),
                (string) ($amount['currency_code'] ?? 'USD'),
                'T0006',
            );
        }

        return Http::response($body, 201);
    }

    private function paypalRetrieve(Request $request): PromiseInterface
    {
        $segments = explode('/', parse_url($request->url(), PHP_URL_PATH) ?: '');
        $order = Cache::get($this->key('paypal', 'order_by_id', (string) end($segments)));

        return $order === null
            ? Http::response(['name' => 'RESOURCE_NOT_FOUND'], 404)
            : Http::response($order, 200);
    }

    private function paypalRefund(Request $request): PromiseInterface
    {
        $requestId = $request->header('PayPal-Request-Id')[0] ?? '';

        if ($requestId !== '' && ($stored = Cache::get($this->key('paypal', 'refund', $requestId))) !== null) {
            return Http::response($stored, 201);
        }

        $data = $request->data();

        $refund = [
            'id' => strtoupper(Str::random(17)),
            'status' => 'COMPLETED',
            'amount' => (array) ($data['amount'] ?? ['currency_code' => 'USD', 'value' => '0.00']),
        ];

        Cache::put($this->key('paypal', 'refund', $requestId), $refund, now()->addHours(self::TTL_HOURS));

        return Http::response($refund, 201);
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $intent
     * @param  array<string, mixed>  $body
     */
    private function remember(string $provider, string $key, array $intent, array $body, int $status): void
    {
        if ($key === '') {
            return;
        }

        Cache::put(
            $this->key($provider, 'intent', $key),
            ['intent' => $intent, 'body' => $body, 'status' => $status],
            now()->addHours(self::TTL_HOURS),
        );

        Cache::put($this->key($provider, 'intent_by_id', (string) $intent['id']), $intent, now()->addHours(self::TTL_HOURS));
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  array<string, mixed>  $body
     */
    private function rememberPaypal(string $requestId, string $bucket, array $order, array $body, int $status): void
    {
        if ($requestId !== '') {
            Cache::put(
                $this->key('paypal', $bucket, $requestId),
                ['body' => $body, 'status' => $status],
                now()->addHours(self::TTL_HOURS),
            );
        }

        Cache::put($this->key('paypal', 'order_by_id', (string) $order['id']), $order, now()->addHours(self::TTL_HOURS));
    }

    /**
     * Records a settled money movement so `payments:reconcile` has a provider
     * ledger to compare against — otherwise the simulated world would always
     * look like "the provider has nothing".
     */
    private function settle(string $provider, string $transactionId, int $amountMinor, string $currency, string $type): void
    {
        $ledger = (array) Cache::get($this->key($provider, 'ledger', 'all'), []);

        $ledger[] = $provider === 'stripe'
            ? [
                'id' => 'txn_sim_'.Str::random(16),
                'object' => 'balance_transaction',
                'amount' => $amountMinor,
                'currency' => strtolower($currency),
                'created' => now()->timestamp,
                'source' => $transactionId,
                'status' => 'available',
                'type' => $type,
            ]
            : [
                'transaction_info' => [
                    'transaction_id' => $transactionId,
                    'transaction_status' => 'S',
                    'transaction_event_code' => $type,
                    'transaction_initiation_date' => now()->toIso8601ZuluString(),
                    'transaction_amount' => [
                        'currency_code' => $currency,
                        'value' => number_format($amountMinor / 100, 2, '.', ''),
                    ],
                ],
            ];

        Cache::put($this->key($provider, 'ledger', 'all'), array_slice($ledger, -200), now()->addHours(self::TTL_HOURS));
    }

    /** @return list<array<string, mixed>> */
    private function settledTransactions(string $provider): array
    {
        return array_values((array) Cache::get($this->key($provider, 'ledger', 'all'), []));
    }

    private function key(string $provider, string $bucket, string $id): string
    {
        return "simulator:{$provider}:{$bucket}:".sha1($id);
    }
}

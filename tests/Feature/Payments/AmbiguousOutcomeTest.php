<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Chaos\ChaosMonkey;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\ProbePaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAuditLog;
use App\Payments\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

/**
 * "The request left, the answer never came back."
 *
 * Everything here is about one rule: after a timeout we find out what happened,
 * we never try again.
 */
class AmbiguousOutcomeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_timeout_parks_the_payment_as_unknown_instead_of_failing_it(): void
    {
        Queue::fake();
        $stripe = (new FakeStripeApi)->bind();
        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_TIMEOUT);

        $payment = app(PaymentService::class)->pay($this->order());

        $this->assertSame(PaymentStatus::Unknown, $payment->status);
        $this->assertNotNull($payment->ambiguous_at);
        // Nothing reached the provider in this test, but the system cannot know
        // that — which is exactly why it refuses to conclude anything.
        $this->assertSame(0, $stripe->intentsCreated);

        Queue::assertPushed(ProbePaymentStatus::class);
    }

    #[Test]
    public function an_ambiguous_payment_blocks_a_second_charge_attempt(): void
    {
        Queue::fake();
        $stripe = (new FakeStripeApi)->bind();
        $order = $this->order();

        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_TIMEOUT);
        $first = app(PaymentService::class)->pay($order);

        app(ChaosMonkey::class)->force(null);
        $second = app(PaymentService::class)->pay($order->refresh());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::count());
        // The critical assertion: no charge was issued while the outcome of the
        // first one was still unknown.
        $this->assertSame(0, $stripe->intentsCreated);
    }

    #[Test]
    public function the_probe_finds_the_charge_the_provider_already_made_and_does_not_charge_again(): void
    {
        Queue::fake();
        $order = $this->order();

        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_TIMEOUT);
        $payment = app(PaymentService::class)->pay($order);
        app(ChaosMonkey::class)->force(null);

        // Stripe did take the money; we simply never received the response.
        $stripe = (new FakeStripeApi)->bind();
        $intentId = $stripe->registerExistingCharge($payment->idempotency_key, $order->amount_minor);

        app()->call([new ProbePaymentStatus($payment->id, 1), 'handle']);

        $payment->refresh();

        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame($intentId, $payment->provider_payment_id);
        $this->assertNull($payment->ambiguous_at);
        // The replay resolved the state without creating a second intent.
        $this->assertSame(0, $stripe->intentsCreated);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    #[Test]
    public function the_probe_replays_the_request_and_the_customer_is_charged_exactly_once(): void
    {
        Queue::fake();
        $order = $this->order();

        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_TIMEOUT);
        $payment = app(PaymentService::class)->pay($order);
        app(ChaosMonkey::class)->force(null);

        // This time the original request genuinely never reached Stripe, so the
        // replay is what performs the charge. That is still correct: the same
        // idempotency key means the customer is charged once, whether the first
        // attempt landed or not.
        $stripe = (new FakeStripeApi)->bind();

        app()->call([new ProbePaymentStatus($payment->id, 1), 'handle']);

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    #[Test]
    public function a_charge_the_provider_rejected_is_concluded_as_never_having_happened(): void
    {
        Queue::fake();
        // One probe only, so the schedule is exhausted immediately.
        config(['payments.reconciliation.probe_delays' => [1]]);

        $order = $this->order();
        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_TIMEOUT);
        $payment = app(PaymentService::class)->pay($order);
        app(ChaosMonkey::class)->force(null);

        // Stripe rejects the replay outright and knows nothing about the key:
        // between them, that is solid evidence no money moved.
        Http::fake([
            '*/v1/payment_intents/search*' => Http::response(['object' => 'search_result', 'data' => []]),
            '*/v1/payment_intents' => Http::response([
                'error' => ['type' => 'invalid_request_error', 'message' => 'No such payment_method'],
            ], 400),
        ]);

        app()->call([new ProbePaymentStatus($payment->id, 1), 'handle']);

        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status);
        $this->assertSame('not_found_at_provider', $payment->failure_code);
    }

    #[Test]
    public function the_ambiguity_is_written_to_the_audit_log_with_the_next_step(): void
    {
        Queue::fake();
        (new FakeStripeApi)->bind();
        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_TIMEOUT);

        app(PaymentService::class)->pay($this->order());

        $entry = PaymentAuditLog::where('action', 'payment.outcome_unknown')->firstOrFail();

        $this->assertStringContainsString('do NOT re-charge', (string) $entry->context['next_step']);
    }

    #[Test]
    public function the_chaos_header_reproduces_the_scenario_over_http(): void
    {
        Queue::fake();
        (new FakeStripeApi)->bind();
        $order = $this->order();

        $response = $this->withHeaders(['X-Chaos' => 'timeout'])
            ->postJson("/api/orders/{$order->public_id}/pay");

        $response->assertSuccessful();
        $this->assertSame('unknown', $response->json('payment.status'));
        $this->assertNotNull($response->json('payment.ambiguous_since'));
    }

    private function order(): Order
    {
        return Order::factory()->currency('USD', 10_000)->create();
    }
}

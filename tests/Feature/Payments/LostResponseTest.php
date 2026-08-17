<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Chaos\ChaosMonkey;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\ProbePaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Services\PaymentService;
use App\Payments\Services\PaymentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

/**
 * The worst case in the whole system: the provider DID take the money, and the
 * only thing that failed was our ability to hear about it.
 *
 * A timeout on the way out is survivable — nothing happened. A timeout on the
 * way back means the customer has been charged and we do not know it. Retrying
 * there is how people get billed twice.
 */
class LostResponseTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_lost_response_leaves_the_payment_unknown_although_the_charge_went_through(): void
    {
        Queue::fake();
        $stripe = (new FakeStripeApi)->bind();
        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_LOST_RESPONSE);

        $payment = app(PaymentService::class)->pay($this->order());

        // The provider processed the request — this is what makes the scenario
        // different from a plain timeout.
        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame(PaymentStatus::Unknown, $payment->status);
        $this->assertNotNull($payment->ambiguous_at);
        $this->assertNull($payment->provider_payment_id, 'we never learned the id, that is the whole problem');

        Queue::assertPushed(ProbePaymentStatus::class);
    }

    #[Test]
    public function the_probe_recovers_the_original_charge_without_creating_a_second_one(): void
    {
        Queue::fake();
        $stripe = (new FakeStripeApi)->bind();
        $order = $this->order();

        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_LOST_RESPONSE);
        $payment = app(PaymentService::class)->pay($order);
        app(ChaosMonkey::class)->force(null);

        app()->call([new ProbePaymentStatus($payment->id, 1), 'handle']);

        $payment->refresh();

        // One charge at the provider, before and after the recovery.
        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->provider_payment_id);
        $this->assertNull($payment->ambiguous_at);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    public function resolving_the_payment_clears_the_stale_failure_text(): void
    {
        Queue::fake();
        (new FakeStripeApi)->bind();

        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_LOST_RESPONSE);
        $payment = app(PaymentService::class)->pay($this->order());
        app(ChaosMonkey::class)->force(null);

        $this->assertNotNull($payment->failure_message);

        app()->call([new ProbePaymentStatus($payment->id, 1), 'handle']);

        // A succeeded payment still carrying "outcome unknown" would mislead
        // every human and every API consumer that reads it later.
        $this->assertNull($payment->refresh()->failure_message);
        $this->assertNull($payment->failure_code);
    }

    #[Test]
    public function a_webhook_can_resolve_it_before_the_probe_ever_runs(): void
    {
        Queue::fake();
        $stripe = (new FakeStripeApi)->bind();
        $order = $this->order();

        app(ChaosMonkey::class)->force(ChaosMonkey::MODE_LOST_RESPONSE);
        $payment = app(PaymentService::class)->pay($order);
        app(ChaosMonkey::class)->force(null);

        // The provider's own notification arrives first. It finds the payment
        // through the idempotency key we stamped into metadata, because we have
        // no provider id to match on.
        $intent = $stripe->intentsByKey[$payment->idempotency_key];

        app(PaymentStateMachine::class)->applyPaymentStatus(
            payment: $payment,
            incoming: PaymentStatus::Succeeded,
            occurredAt: now(),
            attributes: ['provider_payment_id' => $intent['id']],
            actor: 'webhook:stripe',
        );

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);

        // The probe then finds nothing to do rather than racing it.
        app()->call([new ProbePaymentStatus($payment->id, 1), 'handle']);

        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
    }

    private function order(): Order
    {
        return Order::factory()->currency('USD', 10_000)->create();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\WebhookEventStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAuditLog;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SendsWebhooks;
use Tests\TestCase;

/**
 * Providers do not promise delivery order. `payment_intent.succeeded` arriving
 * before `payment_intent.processing` is routine, and applying events in arrival
 * order would silently walk a paid order backwards.
 */
class OutOfOrderWebhookTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function a_late_processing_event_cannot_undo_a_success(): void
    {
        [$order, $payment] = $this->pendingPayment();

        // Arrives first, though it happened second (created 1735689600).
        $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded'))->assertSuccessful();
        // Arrives second, though it happened first (created 1735689540).
        $this->postStripeWebhook($this->stripeFixture('payment_intent.processing'))->assertSuccessful();

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);

        $late = WebhookEvent::where('event_type', 'payment_intent.processing')->firstOrFail();
        $this->assertSame(WebhookEventStatus::Superseded, $late->status);
    }

    #[Test]
    public function the_superseded_event_is_explained_in_the_audit_log(): void
    {
        $this->pendingPayment();

        $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded'));
        $this->postStripeWebhook($this->stripeFixture('payment_intent.processing'));

        $entry = PaymentAuditLog::where('action', 'payment.event_superseded')->firstOrFail();

        $this->assertSame('succeeded', $entry->from_status);
        $this->assertSame('processing', $entry->to_status);
    }

    #[Test]
    public function events_arriving_in_the_natural_order_still_work(): void
    {
        [$order, $payment] = $this->pendingPayment();

        $this->postStripeWebhook($this->stripeFixture('payment_intent.processing'));
        $this->assertSame(PaymentStatus::Processing, $payment->refresh()->status);
        $this->assertSame(OrderStatus::AwaitingPayment, $order->refresh()->status);

        $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded'));
        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    #[Test]
    public function a_retry_that_succeeds_after_a_failure_is_allowed_to_move_forward(): void
    {
        [$order, $payment] = $this->pendingPayment();

        // failed (1735689700) then succeeded — but the success event is older,
        // so it must NOT win here. Give the success a later timestamp to model
        // the real "customer retried the same intent" sequence.
        $this->postStripeWebhook($this->stripeFixture('payment_intent.payment_failed'));
        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status);

        $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded', [
            'id' => 'evt_3PsandboxSucceededRetry',
            'created' => 1735689800,
            'data.object.created' => 1735689800,
        ]));

        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    /** @return array{0: Order, 1: Payment} */
    private function pendingPayment(): array
    {
        $order = Order::factory()->currency('USD', 10_000)->create();

        $payment = Payment::factory()->forOrder($order)->create([
            'status' => PaymentStatus::Pending,
            'provider_payment_id' => 'pi_3PsandboxSucceeded01',
        ]);

        return [$order, $payment];
    }
}

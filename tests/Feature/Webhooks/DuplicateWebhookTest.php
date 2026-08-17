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
 * Providers redeliver constantly — after a slow response, a 500, a deploy, or
 * for no reason at all. The second delivery must be inert.
 */
class DuplicateWebhookTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function the_same_event_delivered_twice_changes_state_once(): void
    {
        [$order, $payment] = $this->pendingPayment();
        $event = $this->stripeFixture('payment_intent.succeeded');

        $this->postStripeWebhook($event)->assertSuccessful();
        $this->postStripeWebhook($event)->assertSuccessful();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);

        // Exactly one status transition, no matter how many deliveries.
        $this->assertSame(1, PaymentAuditLog::query()
            ->where('action', 'payment.status_changed')
            ->where('payment_id', $payment->id)
            ->count());
    }

    #[Test]
    public function the_redelivery_is_recorded_as_a_duplicate_rather_than_discarded(): void
    {
        $this->pendingPayment();
        $event = $this->stripeFixture('payment_intent.succeeded');

        $this->postStripeWebhook($event);
        $this->postStripeWebhook($event);

        $original = WebhookEvent::where('provider_event_id', 'evt_3PsandboxSucceeded01')->firstOrFail();
        $duplicate = WebhookEvent::where('duplicate_of_id', $original->id)->firstOrFail();

        $this->assertSame(WebhookEventStatus::Processed, $original->status);
        $this->assertSame(WebhookEventStatus::Duplicate, $duplicate->status);
        // Delivery history survives, which is what you actually want during an
        // incident review.
        $this->assertSame(2, WebhookEvent::count());
        $this->assertSame($original->id, $duplicate->duplicate_of_id);
        $this->assertNotNull($duplicate->processed_at);
    }

    #[Test]
    public function a_third_delivery_is_also_inert(): void
    {
        [$order, $payment] = $this->pendingPayment();
        $event = $this->stripeFixture('payment_intent.succeeded');

        $this->postStripeWebhook($event);
        $this->postStripeWebhook($event);
        $this->postStripeWebhook($event);

        $this->assertSame(3, WebhookEvent::count());
        $this->assertSame(2, WebhookEvent::where('status', WebhookEventStatus::Duplicate)->count());
        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertSame(10_000, $order->refresh()->paid_amount_minor);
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

<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Enums\DisputeStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Enums\WebhookEventStatus;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SendsWebhooks;
use Tests\TestCase;

class PayPalWebhookTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function an_unverifiable_transmission_is_rejected(): void
    {
        $response = $this->postPayPalWebhook(
            $this->paypalFixture('PAYMENT.CAPTURE.COMPLETED'),
            verified: false,
        );

        $response->assertStatus(400);
        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_request_without_the_paypal_headers_is_rejected(): void
    {
        $this->fakePayPalVerification();

        $this->postJson('/webhooks/paypal', $this->paypalFixture('PAYMENT.CAPTURE.COMPLETED'))
            ->assertStatus(400);

        $this->assertSame(0, WebhookEvent::count());
    }

    #[Test]
    public function a_completed_capture_marks_the_payment_paid(): void
    {
        [$order, $payment] = $this->pendingPayPalPayment();

        $this->postPayPalWebhook($this->paypalFixture('PAYMENT.CAPTURE.COMPLETED', [
            // custom_id carries our idempotency key, which is how the event
            // finds its payment even before we know any PayPal ids.
            'resource.custom_id' => $payment->idempotency_key,
        ]))->assertSuccessful();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame('3C679366HH908993F', $payment->provider_capture_id);
        $this->assertSame('5O190127TN364715T', $payment->provider_payment_id);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    #[Test]
    public function paypal_events_are_deduplicated_too(): void
    {
        [, $payment] = $this->pendingPayPalPayment();
        $event = $this->paypalFixture('PAYMENT.CAPTURE.COMPLETED', [
            'resource.custom_id' => $payment->idempotency_key,
        ]);

        $this->postPayPalWebhook($event);
        $this->postPayPalWebhook($event);

        $this->assertSame(2, WebhookEvent::count());
        $this->assertSame(1, WebhookEvent::where('status', WebhookEventStatus::Duplicate)->count());
    }

    #[Test]
    public function a_paypal_dispute_moves_the_order_to_disputed(): void
    {
        [$order, $payment] = $this->pendingPayPalPayment();

        $this->postPayPalWebhook($this->paypalFixture('PAYMENT.CAPTURE.COMPLETED', [
            'resource.custom_id' => $payment->idempotency_key,
        ]));

        $this->postPayPalWebhook($this->paypalFixture('CUSTOMER.DISPUTE.CREATED', [
            'resource.disputed_transactions.0.custom' => $payment->idempotency_key,
        ]))->assertSuccessful();

        $dispute = Dispute::firstOrFail();
        $this->assertSame(Provider::PayPal, $dispute->provider);
        $this->assertSame(DisputeStatus::NeedsResponse, $dispute->status);
        // "100.00" USD parsed back into minor units without touching a float.
        $this->assertSame(10_000, $dispute->amount_minor);
        $this->assertSame(OrderStatus::Disputed, $order->refresh()->status);
    }

    /** @return array{0: Order, 1: Payment} */
    private function pendingPayPalPayment(): array
    {
        $order = Order::factory()->currency('USD', 10_000)->create(['reference' => 'ORD-SANDBOX-0001']);

        $payment = Payment::factory()->forOrder($order)->paypal()->create([
            'status' => PaymentStatus::Pending,
        ]);

        return [$order, $payment];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Enums\DisputeStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Services\PaymentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SendsWebhooks;
use Tests\TestCase;

class DisputeWebhookTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function a_chargeback_moves_the_order_out_of_paid(): void
    {
        [$order, $payment] = $this->paidOrder();

        $this->postStripeWebhook($this->stripeFixture('charge.dispute.created'))->assertSuccessful();

        $dispute = Dispute::firstOrFail();
        $this->assertSame($payment->id, $dispute->payment_id);
        $this->assertSame(DisputeStatus::NeedsResponse, $dispute->status);
        $this->assertSame(10_000, $dispute->amount_minor);
        $this->assertSame('fraudulent', $dispute->reason);

        // The money is contested, so the order must stop reading as paid —
        // otherwise fulfilment keeps shipping against a chargeback.
        $this->assertSame(OrderStatus::Disputed, $order->refresh()->status);
        // The payment itself is untouched: it did succeed, and that is a fact.
        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
    }

    #[Test]
    public function a_later_success_event_cannot_drag_the_order_back_to_paid(): void
    {
        [$order] = $this->paidOrder();

        $this->postStripeWebhook($this->stripeFixture('charge.dispute.created'));
        $this->assertSame(OrderStatus::Disputed, $order->refresh()->status);

        // Order status is derived from the rows that exist, not from whichever
        // event landed most recently — so the open dispute keeps winning.
        $this->postStripeWebhook($this->stripeFixture('payment_intent.succeeded', [
            'id' => 'evt_late_success',
            'created' => 1735862400,
        ]));

        $this->assertSame(OrderStatus::Disputed, $order->refresh()->status);
    }

    #[Test]
    public function losing_the_dispute_is_a_distinct_terminal_state(): void
    {
        [$order] = $this->paidOrder();

        $this->postStripeWebhook($this->stripeFixture('charge.dispute.created'));
        $this->postStripeWebhook($this->stripeFixture('charge.dispute.created', [
            'id' => 'evt_dispute_closed',
            'type' => 'charge.dispute.closed',
            'created' => 1736000000,
            'data.object.status' => 'lost',
        ]));

        $this->assertSame(DisputeStatus::Lost, Dispute::firstOrFail()->status);
        $this->assertSame(OrderStatus::ChargebackLost, $order->refresh()->status);
    }

    /** @return array{0: Order, 1: Payment} */
    private function paidOrder(): array
    {
        $order = Order::factory()->currency('USD', 10_000)->create();

        $payment = Payment::factory()->forOrder($order)->succeeded()->create([
            'provider_payment_id' => 'pi_3PsandboxSucceeded01',
            'provider_capture_id' => 'ch_3PsandboxSucceeded01',
        ]);

        app(PaymentStateMachine::class)->syncOrder($order);

        return [$order->refresh(), $payment];
    }
}

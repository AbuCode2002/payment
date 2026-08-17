<?php

declare(strict_types=1);

namespace Tests\Feature\Refunds;

use App\Enums\OrderStatus;
use App\Enums\RefundStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Payments\Services\PaymentStateMachine;
use App\Payments\Services\RefundService;
use App\Support\Money;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\Support\SendsWebhooks;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;
    use SendsWebhooks;

    #[Test]
    public function a_full_refund_settles_the_order(): void
    {
        (new FakeStripeApi)->bind();
        [$order, $payment] = $this->paidOrder();

        $refund = app(RefundService::class)->refund($payment);

        $this->assertSame(RefundStatus::Succeeded, $refund->status);
        $this->assertSame(10_000, $refund->amount_minor);
        $this->assertSame(OrderStatus::Refunded, $order->refresh()->status);
        $this->assertSame(10_000, $order->refunded_amount_minor);
    }

    #[Test]
    public function a_partial_refund_leaves_the_order_partially_refunded(): void
    {
        (new FakeStripeApi)->bind();
        [$order, $payment] = $this->paidOrder();

        app(RefundService::class)->refund($payment, Money::of(2_500, 'USD'));

        $this->assertSame(OrderStatus::PartiallyRefunded, $order->refresh()->status);
        $this->assertSame(2_500, $order->refunded_amount_minor);
        $this->assertSame(7_500, $payment->refresh()->refundableMoney()->amount);
    }

    #[Test]
    public function refunds_cannot_exceed_what_was_actually_taken(): void
    {
        (new FakeStripeApi)->bind();
        [, $payment] = $this->paidOrder();

        app(RefundService::class)->refund($payment, Money::of(7_000, 'USD'));

        $this->expectException(DomainException::class);
        app(RefundService::class)->refund($payment->refresh(), Money::of(4_000, 'USD'));
    }

    #[Test]
    public function a_refund_must_be_issued_in_the_currency_of_the_original_payment(): void
    {
        (new FakeStripeApi)->bind();
        // Catalogue currency and charge currency differ all the time; the money
        // still has to go back the way it came.
        $order = Order::factory()->currency('KZT', 4_785_000)->create();
        $payment = Payment::factory()->forOrder($order)->succeeded()->create();
        app(PaymentStateMachine::class)->syncOrder($order);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('currency of the original payment (KZT)');

        app(RefundService::class)->refund($payment, Money::of(1_000, 'USD'));
    }

    #[Test]
    public function a_kzt_payment_is_refunded_in_kzt(): void
    {
        (new FakeStripeApi)->bind();
        $order = Order::factory()->currency('KZT', 4_785_000)->create();
        $payment = Payment::factory()->forOrder($order)->succeeded()->create();
        app(PaymentStateMachine::class)->syncOrder($order);

        $refund = app(RefundService::class)->refund($payment->refresh());

        $this->assertSame('KZT', $refund->currency_code);
        $this->assertSame(4_785_000, $refund->amount_minor);
    }

    #[Test]
    public function the_same_refund_request_key_never_refunds_twice(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        [, $payment] = $this->paidOrder();

        $first = app(RefundService::class)->refund($payment, Money::of(2_500, 'USD'), requestKey: 'ui-click-42');
        $second = app(RefundService::class)->refund($payment->refresh(), Money::of(2_500, 'USD'), requestKey: 'ui-click-42');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Refund::count());
        $this->assertSame(1, $stripe->refundsCreated);
    }

    #[Test]
    public function a_refund_made_in_the_stripe_dashboard_is_imported_from_the_webhook(): void
    {
        [$order, $payment] = $this->paidOrder();

        // Nobody called our API — this refund was issued outside the system.
        $this->postStripeWebhook($this->stripeFixture('charge.refunded'))->assertSuccessful();

        $refund = Refund::firstOrFail();
        $this->assertSame('re_3PsandboxRefund01', $refund->provider_refund_id);
        $this->assertSame(2_500, $refund->amount_minor);
        $this->assertSame(RefundStatus::Succeeded, $refund->status);
        $this->assertSame(OrderStatus::PartiallyRefunded, $order->refresh()->status);
    }

    #[Test]
    public function the_refund_endpoint_rejects_an_over_refund_with_422(): void
    {
        (new FakeStripeApi)->bind();
        [, $payment] = $this->paidOrder();

        $this->postJson("/api/payments/{$payment->public_id}/refunds", ['amount_minor' => 20_000])
            ->assertStatus(422)
            ->assertJsonPath('error', 'refund_rejected');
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

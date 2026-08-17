<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\DTO\ChargeRequest;
use App\Payments\Providers\StripeProvider;
use App\Payments\Services\IdempotencyKeys;
use App\Payments\Services\PaymentService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

class IdempotentChargeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function calling_charge_twice_with_the_same_idempotency_key_creates_one_transaction(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        $provider = app(StripeProvider::class);

        $request = new ChargeRequest(
            idempotencyKey: IdempotencyKeys::forCharge('11111111-1111-1111-1111-111111111111', 1),
            amount: Money::of(10_000, 'USD'),
            orderReference: 'ORD-IDEMPOTENT-01',
        );

        $first = $provider->charge($request);
        $second = $provider->charge($request);

        // Two HTTP calls went out, but only one PaymentIntent exists: the
        // second call was answered from Stripe's idempotency record.
        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame($first->providerPaymentId, $second->providerPaymentId);
        $this->assertSame(PaymentStatus::Succeeded, $second->status);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key'));
    }

    #[Test]
    public function a_double_clicked_pay_button_produces_one_payment_and_one_charge(): void
    {
        $stripe = (new FakeStripeApi)->bind();
        $order = $this->order();

        $first = app(PaymentService::class)->pay($order);
        $second = app(PaymentService::class)->pay($order);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $stripe->intentsCreated);
        $this->assertSame(PaymentStatus::Succeeded, $second->status);
    }

    #[Test]
    public function the_second_request_is_deduplicated_while_the_first_is_still_in_flight(): void
    {
        // The genuinely dangerous window: the first charge has not settled yet,
        // so there is no "already paid" flag to lean on.
        $stripe = (new FakeStripeApi(intentStatus: 'processing'))->bind();
        $order = $this->order();

        $first = app(PaymentService::class)->pay($order);
        $second = app(PaymentService::class)->pay($order);

        $this->assertSame(PaymentStatus::Processing, $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $stripe->intentsCreated);
    }

    #[Test]
    public function the_idempotency_key_is_derived_and_therefore_reproducible(): void
    {
        (new FakeStripeApi)->bind();
        $order = $this->order();

        $payment = app(PaymentService::class)->pay($order);

        $this->assertSame(
            IdempotencyKeys::forCharge($order->public_id, 1),
            $payment->idempotency_key,
        );

        // Same inputs, same key — in this process and in any other.
        $this->assertSame(
            IdempotencyKeys::forCharge($order->public_id, 1),
            IdempotencyKeys::forCharge($order->public_id, 1),
        );
        $this->assertNotSame(
            IdempotencyKeys::forCharge($order->public_id, 1),
            IdempotencyKeys::forCharge($order->public_id, 2),
        );
    }

    #[Test]
    public function a_declined_card_frees_the_order_for_a_second_attempt_with_a_new_key(): void
    {
        $stripe = (new FakeStripeApi(intentStatus: 'requires_payment_method'))->bind();
        $order = $this->order();

        $first = app(PaymentService::class)->pay($order);
        $this->assertSame(PaymentStatus::Failed, $first->status);

        // A decline is final, so a retry is a genuinely new money movement and
        // must carry a new key — reusing the old one would just replay the
        // decline forever.
        $stripe->respondWith('succeeded');
        $second = app(PaymentService::class)->pay($order->refresh());

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, $second->attempt);
        $this->assertNotSame($first->idempotency_key, $second->idempotency_key);
        $this->assertSame(PaymentStatus::Succeeded, $second->status);
    }

    #[Test]
    public function the_pay_endpoint_is_safe_to_call_twice(): void
    {
        (new FakeStripeApi)->bind();
        $order = $this->order();

        $first = $this->postJson("/api/orders/{$order->public_id}/pay");
        $second = $this->postJson("/api/orders/{$order->public_id}/pay");

        $first->assertSuccessful();
        $second->assertSuccessful();

        $this->assertSame(
            $first->json('payment.id'),
            $second->json('payment.id'),
        );
        $this->assertSame(1, Payment::count());
    }

    private function order(): Order
    {
        return Order::factory()->currency('USD', 10_000)->create();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeApi;
use Tests\TestCase;

/**
 * A provider that understands us and refuses — bad credentials, a malformed
 * request, a disabled account — is giving a final answer, not failing to answer.
 */
class ProviderRejectionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function bad_credentials_close_the_attempt_instead_of_leaving_it_pending(): void
    {
        Http::fake(['*/v1/payment_intents' => Http::response([
            'error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided'],
        ], 401)]);

        $payment = app(PaymentService::class)->pay($this->order());

        // A payment stuck in `pending` counts as in-flight forever, which would
        // block every future attempt on this order.
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertStringContainsString('Invalid API Key', (string) $payment->failure_message);
        $this->assertNull($payment->ambiguous_at, 'a refusal is not an unknown outcome');
    }

    #[Test]
    public function the_order_can_be_paid_once_the_credentials_are_fixed(): void
    {
        Http::fake(['*/v1/payment_intents' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);

        $order = $this->order();
        $first = app(PaymentService::class)->pay($order);
        $this->assertSame(PaymentStatus::Failed, $first->status);

        // Http::fake merges stubs, so a fresh factory would not override the
        // 401. Clearing first is what makes the second attempt meaningful.
        Http::clearResolvedInstances();
        app()->forgetInstance(Factory::class);
        (new FakeStripeApi)->bind();

        $second = app(PaymentService::class)->pay($order->refresh());

        $this->assertSame(PaymentStatus::Succeeded, $second->status);
        $this->assertSame(2, $second->attempt);
        $this->assertNotSame($first->idempotency_key, $second->idempotency_key);
        $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
    }

    #[Test]
    public function the_pay_endpoint_answers_rather_than_returning_a_500(): void
    {
        Http::fake(['*/v1/payment_intents' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);

        $order = $this->order();

        $this->postJson("/api/orders/{$order->public_id}/pay")
            ->assertSuccessful()
            ->assertJsonPath('payment.status', 'failed');
    }

    private function order(): Order
    {
        return Order::factory()->currency('USD', 10_000)->create();
    }
}

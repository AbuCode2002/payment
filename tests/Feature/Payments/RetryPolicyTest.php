<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Payments\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RetryPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep the exponential backoff shape, drop the wall-clock cost.
        config(['payments.http.backoff_ms' => 0]);
    }

    #[Test]
    public function transient_server_errors_are_retried_until_they_succeed(): void
    {
        Http::fake([
            '*/v1/payment_intents' => Http::sequence()
                ->pushStatus(503)
                ->pushStatus(503)
                ->push($this->intent(), 200),
        ]);

        $payment = app(PaymentService::class)->pay($this->order());

        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        Http::assertSentCount(3);
    }

    #[Test]
    public function a_declined_card_is_never_retried(): void
    {
        // A 402 is a decision, not a glitch. Retrying it burns rate limit and
        // keeps the customer waiting for an answer we already have.
        Http::fake([
            '*/v1/payment_intents' => Http::response([
                'error' => [
                    'type' => 'card_error',
                    'code' => 'card_declined',
                    'message' => 'Your card was declined.',
                    'payment_intent' => $this->intent(status: 'requires_payment_method'),
                ],
            ], 402),
        ]);

        $payment = app(PaymentService::class)->pay($this->order());

        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame('card_declined', $payment->failure_code);
        Http::assertSentCount(1);
    }

    #[Test]
    public function exhausted_retries_end_in_an_unknown_outcome_not_a_failure(): void
    {
        Queue::fake();
        Http::fake(['*/v1/payment_intents' => Http::response(['error' => ['message' => 'oops']], 503)]);

        $payment = app(PaymentService::class)->pay($this->order());

        // Marking this "failed" would be a guess. The provider might have taken
        // the money on the request whose response we never trusted.
        $this->assertSame(PaymentStatus::Unknown, $payment->status);
        $this->assertNotNull($payment->ambiguous_at);
        Http::assertSentCount(3);
    }

    /** @return array<string, mixed> */
    private function intent(string $status = 'succeeded'): array
    {
        return [
            'id' => 'pi_retrytest0001',
            'object' => 'payment_intent',
            'amount' => 10_000,
            'currency' => 'usd',
            'status' => $status,
            'latest_charge' => 'ch_retrytest0001',
            'last_payment_error' => $status === 'requires_payment_method'
                ? ['code' => 'card_declined', 'message' => 'Your card was declined.']
                : null,
        ];
    }

    private function order(): Order
    {
        return Order::factory()->currency('USD', 10_000)->create();
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Services\IdempotencyKeys;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Payment> */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'provider' => Provider::Stripe,
            'attempt' => 1,
            'status' => PaymentStatus::Pending,
            'currency_code' => 'USD',
            'amount_minor' => 10_000,
            'requested_at' => now(),
            'idempotency_key' => (string) Str::uuid(),
            'provider_payload' => ['charge_request' => ['description' => 'factory']],
        ];
    }

    public function configure(): static
    {
        // Keep the factory honest: the key must be the derived one, not random,
        // or tests would pass while production behaviour differs.
        return $this->afterMaking(function (Payment $payment) {
            if ($payment->order_id !== null && $payment->relationLoaded('order') === false) {
                $order = Order::find($payment->order_id);

                if ($order !== null) {
                    $payment->idempotency_key = IdempotencyKeys::forCharge($order->public_id, $payment->attempt);
                    $payment->currency_code = $order->currency_code;
                    $payment->amount_minor = $order->amount_minor;
                }
            }
        });
    }

    public function forOrder(Order $order, int $attempt = 1): static
    {
        return $this->state(fn () => [
            'order_id' => $order->id,
            'attempt' => $attempt,
            'currency_code' => $order->currency_code,
            'amount_minor' => $order->amount_minor,
            'idempotency_key' => IdempotencyKeys::forCharge($order->public_id, $attempt),
        ]);
    }

    public function succeeded(): static
    {
        return $this->state(fn () => [
            'status' => PaymentStatus::Succeeded,
            'provider_payment_id' => 'pi_'.Str::random(24),
            'provider_capture_id' => 'ch_'.Str::random(24),
            'provider_status' => 'succeeded',
            'succeeded_at' => now(),
            'last_event_rank' => PaymentStatus::Succeeded->rank(),
            'last_event_at' => now(),
        ]);
    }

    public function paypal(): static
    {
        return $this->state(fn () => ['provider' => Provider::PayPal]);
    }
}

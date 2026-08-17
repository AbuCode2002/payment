<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Provider;
use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Refund> */
class RefundFactory extends Factory
{
    protected $model = Refund::class;

    public function definition(): array
    {
        $payment = Payment::factory();

        return [
            'public_id' => (string) Str::uuid(),
            'payment_id' => $payment,
            'order_id' => fn (array $attributes) => Payment::find($attributes['payment_id'])?->order_id,
            'provider' => Provider::Stripe,
            'idempotency_key' => (string) Str::uuid(),
            'currency_code' => 'USD',
            'amount_minor' => 1_000,
            'status' => RefundStatus::Pending,
        ];
    }

    public function succeeded(): static
    {
        return $this->state(fn () => [
            'status' => RefundStatus::Succeeded,
            'provider_refund_id' => 're_'.Str::random(24),
            'succeeded_at' => now(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DisputeStatus;
use App\Enums\Provider;
use App\Models\Dispute;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Dispute> */
class DisputeFactory extends Factory
{
    protected $model = Dispute::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'payment_id' => Payment::factory()->succeeded(),
            'order_id' => fn (array $attributes) => Payment::find($attributes['payment_id'])?->order_id,
            'provider' => Provider::Stripe,
            'provider_dispute_id' => 'dp_'.Str::random(24),
            'currency_code' => 'USD',
            'amount_minor' => 10_000,
            'status' => DisputeStatus::NeedsResponse,
            'reason' => 'fraudulent',
            'opened_at' => now(),
        ];
    }
}

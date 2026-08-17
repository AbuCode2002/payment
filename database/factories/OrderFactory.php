<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $currency = fake()->randomElement(['USD', 'EUR', 'KZT']);
        $amount = fake()->numberBetween(500, 500_000);
        $rate = match ($currency) {
            'USD' => '1.0000000000',
            'EUR' => '1.0800000000',
            default => '0.0021000000',
        };

        return [
            'public_id' => (string) Str::uuid(),
            'reference' => 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(8)),
            'customer_email' => fake()->safeEmail(),
            'currency_code' => $currency,
            'amount_minor' => $amount,
            'base_currency_code' => 'USD',
            'base_amount_minor' => (int) bcmul((string) $amount, $rate, 0),
            'exchange_rate' => $rate,
            'exchange_rate_date' => now()->toDateString(),
            'status' => OrderStatus::AwaitingPayment,
            'metadata' => [],
        ];
    }

    public function currency(string $code, ?int $amountMinor = null): static
    {
        $rate = match (strtoupper($code)) {
            'USD' => '1.0000000000',
            'EUR' => '1.0800000000',
            'KZT' => '0.0021000000',
            default => '1.0000000000',
        };

        return $this->state(fn (array $attributes) => [
            'currency_code' => strtoupper($code),
            'amount_minor' => $amountMinor ?? $attributes['amount_minor'],
            'exchange_rate' => $rate,
            'base_amount_minor' => (int) bcmul((string) ($amountMinor ?? $attributes['amount_minor']), $rate, 0),
        ]);
    }
}

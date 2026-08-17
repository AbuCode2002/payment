<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Currency\Exceptions\MissingExchangeRateException;
use App\Currency\ExchangeRateService;
use App\Enums\OrderStatus;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Services\OrderService;
use App\Payments\Services\PaymentStateMachine;
use App\Reporting\RevenueReport;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RevenueReportTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_order_freezes_the_rate_it_was_priced_with(): void
    {
        $order = app(OrderService::class)->create(Money::of(478_500, 'KZT'));

        // 478500 tiyn / 478.5 KZT-per-USD == 1000 cents
        $this->assertSame('USD', $order->base_currency_code);
        $this->assertSame(1_000, $order->base_amount_minor);
        $this->assertSame(now()->toDateString(), $order->exchange_rate_date->toDateString());
    }

    #[Test]
    public function a_later_rate_change_does_not_move_historical_revenue(): void
    {
        $order = app(OrderService::class)->create(Money::of(478_500, 'KZT'));
        $this->markPaid($order);

        $before = app(RevenueReport::class)
            ->build(now()->subDay(), now()->addDay());

        // The tenge halves overnight.
        ExchangeRate::updateOrCreate(
            ['base_code' => 'USD', 'quote_code' => 'KZT', 'rate_date' => now()->addDay()->toDateString()],
            ['rate' => '957.0000000000', 'source' => 'test', 'fetched_at' => now()],
        );

        $after = app(RevenueReport::class)
            ->build(now()->subDay(), now()->addDay());

        $this->assertSame(
            $before['totals']['gross']['amount_minor'],
            $after['totals']['gross']['amount_minor'],
            'revenue already booked must not change when the rate does',
        );
        $this->assertSame(1_000, $after['totals']['gross']['amount_minor']);
    }

    #[Test]
    public function it_aggregates_three_currencies_into_one_base(): void
    {
        $this->markPaid(app(OrderService::class)->create(Money::of(10_000, 'USD')));   // 100.00 USD
        $this->markPaid(app(OrderService::class)->create(Money::of(9_200, 'EUR')));    // 92.00 EUR -> 100.00 USD
        $this->markPaid(app(OrderService::class)->create(Money::of(4_785_000, 'KZT'))); // -> 100.00 USD

        $report = app(RevenueReport::class)->build(now()->subDay(), now()->addDay());

        $this->assertSame(3, $report['orders']);
        $this->assertSame(30_000, $report['totals']['gross']['amount_minor']);
        $this->assertSame('300.00', $report['totals']['gross']['amount']);
        $this->assertSame(10_000, $report['by_currency']['KZT']['gross_in_base']['amount_minor']);
    }

    #[Test]
    public function refunds_are_subtracted_from_net_revenue(): void
    {
        $order = app(OrderService::class)->create(Money::of(10_000, 'USD'));
        $this->markPaid($order);

        $order->forceFill([
            'refunded_amount_minor' => 2_500,
            'status' => OrderStatus::PartiallyRefunded,
        ])->save();

        $report = app(RevenueReport::class)->build(now()->subDay(), now()->addDay());

        $this->assertSame(10_000, $report['totals']['gross']['amount_minor']);
        $this->assertSame(2_500, $report['totals']['refunded']['amount_minor']);
        $this->assertSame(7_500, $report['totals']['net']['amount_minor']);
    }

    #[Test]
    public function the_endpoint_returns_the_aggregate(): void
    {
        $this->markPaid(app(OrderService::class)->create(Money::of(10_000, 'USD')));

        $this->getJson('/api/reports/revenue')
            ->assertSuccessful()
            ->assertJsonPath('base_currency', 'USD')
            ->assertJsonPath('totals.net.amount_minor', 10_000);
    }

    #[Test]
    public function a_missing_rate_is_an_error_rather_than_a_guess(): void
    {
        ExchangeRate::query()->delete();

        $this->expectException(MissingExchangeRateException::class);

        app(ExchangeRateService::class)->rate('KZT', 'USD', now());
    }

    private function markPaid(Order $order): void
    {
        Payment::factory()->forOrder($order)->succeeded()->create();
        app(PaymentStateMachine::class)->syncOrder($order);
    }
}

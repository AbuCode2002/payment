<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    #[Test]
    public function it_parses_decimals_into_minor_units_without_float_drift(): void
    {
        // The classic float failure: 19.99 * 100 == 1998.9999999999998
        $this->assertSame(1999, Money::fromDecimal('19.99', 'USD')->amount);
        $this->assertSame(11500, Money::fromDecimal('115.00', 'EUR')->amount);
        $this->assertSame(4785000, Money::fromDecimal('47850.00', 'KZT')->amount);
    }

    #[Test]
    public function it_round_trips_through_decimal_representation(): void
    {
        $money = Money::of(123456, 'USD');

        $this->assertSame('1234.56', $money->toDecimal());
        $this->assertSame(123456, Money::fromDecimal($money->toDecimal(), 'USD')->amount);
    }

    #[Test]
    public function it_converts_with_half_up_rounding(): void
    {
        // 1000 * 0.9205 = 920.5 -> 921, not 920
        $this->assertSame(921, Money::of(1000, 'USD')->convertTo('EUR', '0.9205')->amount);
        // Negative amounts round away from zero the same way.
        $this->assertSame(-921, Money::of(-1000, 'USD')->convertTo('EUR', '0.9205')->amount);
    }

    #[Test]
    public function it_refuses_to_mix_currencies(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of(100, 'USD')->plus(Money::of(100, 'EUR'));
    }

    #[Test]
    public function converting_to_the_same_currency_is_a_no_op(): void
    {
        $money = Money::of(4321, 'KZT');

        $this->assertTrue($money->equals($money->convertTo('KZT', '999')));
    }
}

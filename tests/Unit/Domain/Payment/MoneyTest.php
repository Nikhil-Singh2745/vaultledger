<?php

namespace Tests\Unit\Domain\Payment;

use App\Domain\Payment\ValueObjects\Money;
use App\Exceptions\CurrencyMismatchException;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    #[Test]
    public function it_creates_from_cents(): void
    {
        $money = Money::of(5000, 'USD');

        $this->assertSame(5000, $money->amount);
        $this->assertSame('USD', $money->currency);
    }

    #[Test]
    public function it_normalizes_currency_to_uppercase(): void
    {
        $money = Money::of(100, 'usd');
        $this->assertSame('USD', $money->currency);
    }

    #[Test]
    public function it_creates_from_decimal_string(): void
    {
        $money = Money::fromDecimal('49.99', 'USD');
        $this->assertSame(4999, $money->amount);
    }

    #[Test]
    public function it_handles_decimal_rounding(): void
    {
        $money = Money::fromDecimal('1.005', 'USD');
        $this->assertSame(101, $money->amount); // 100.5 rounds to 101
    }

    #[Test]
    public function it_creates_zero(): void
    {
        $money = Money::zero('USD');
        $this->assertTrue($money->isZero());
        $this->assertSame(0, $money->amount);
    }

    #[Test]
    public function it_adds_same_currency(): void
    {
        $a = Money::of(1000, 'USD');
        $b = Money::of(500, 'USD');

        $result = $a->add($b);

        $this->assertSame(1500, $result->amount);
        $this->assertNotSame($a, $result); // Immutable
    }

    #[Test]
    public function it_throws_on_currency_mismatch_during_add(): void
    {
        $this->expectException(CurrencyMismatchException::class);

        Money::of(1000, 'USD')->add(Money::of(500, 'EUR'));
    }

    #[Test]
    public function it_subtracts_same_currency(): void
    {
        $result = Money::of(1000, 'USD')->subtract(Money::of(300, 'USD'));
        $this->assertSame(700, $result->amount);
    }

    #[Test]
    public function it_multiplies_by_float(): void
    {
        $result = Money::of(1000, 'USD')->multiply(0.029);
        $this->assertSame(29, $result->amount); // 1000 * 0.029 = 29
    }

    #[Test]
    public function it_allocates_with_no_remainder(): void
    {
        $money  = Money::of(1000, 'USD');
        $shares = $money->allocate([1, 1]);

        $this->assertCount(2, $shares);
        $this->assertSame(500, $shares[0]->amount);
        $this->assertSame(500, $shares[1]->amount);
    }

    #[Test]
    public function it_allocates_and_distributes_remainder(): void
    {
        $money  = Money::of(100, 'USD');
        $shares = $money->allocate([1, 1, 1]);

        $total = array_sum(array_map(fn ($s) => $s->amount, $shares));
        $this->assertSame(100, $total); // No cents lost

        // The largest ratio gets the remainder — with equal ratios, first gets it
        $this->assertSame(34 + 33 + 33, $total);
    }

    #[Test]
    public function it_throws_on_empty_allocation_ratios(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of(100, 'USD')->allocate([]);
    }

    #[Test]
    public function it_handles_zero_decimal_currency(): void
    {
        $jpy = Money::fromDecimal('150', 'JPY');
        $this->assertSame(150, $jpy->amount);
        $this->assertSame('150', $jpy->formatDecimal()); // No decimal point
    }

    #[Test]
    public function it_converts_to_target_currency(): void
    {
        $usd = Money::of(1000, 'USD');
        $eur = $usd->convertTo('EUR', 0.92);

        $this->assertSame('EUR', $eur->currency);
        $this->assertSame(920, $eur->amount);
    }

    #[Test]
    public function it_formats_decimal_correctly(): void
    {
        $this->assertSame('50.00', Money::of(5000, 'USD')->formatDecimal());
        $this->assertSame('0.01', Money::of(1, 'USD')->formatDecimal());
        $this->assertSame('1000.00', Money::of(100000, 'USD')->formatDecimal());
    }

    #[Test]
    public function it_compares_amounts(): void
    {
        $bigger  = Money::of(200, 'USD');
        $smaller = Money::of(100, 'USD');

        $this->assertTrue($bigger->greaterThan($smaller));
        $this->assertTrue($smaller->lessThan($bigger));
        $this->assertFalse($bigger->equals($smaller));
        $this->assertTrue($bigger->equals(Money::of(200, 'USD')));
    }

    #[Test]
    public function it_checks_sign(): void
    {
        $this->assertTrue(Money::of(100, 'USD')->isPositive());
        $this->assertTrue(Money::of(-100, 'USD')->isNegative());
        $this->assertTrue(Money::zero('USD')->isZero());
    }

    #[Test]
    public function it_is_immutable(): void
    {
        $original = Money::of(1000, 'USD');
        $result   = $original->add(Money::of(500, 'USD'));

        $this->assertSame(1000, $original->amount);
        $this->assertSame(1500, $result->amount);
    }

    #[Test]
    public function it_converts_to_string(): void
    {
        $this->assertSame('USD 50.00', (string) Money::of(5000, 'USD'));
    }
}

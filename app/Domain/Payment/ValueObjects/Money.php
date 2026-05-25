<?php

namespace App\Domain\Payment\ValueObjects;

use App\Exceptions\CurrencyMismatchException;
use InvalidArgumentException;
use OverflowException;

/**
 * Immutable monetary value. Always stored as integer minor units (cents).
 * Zero-decimal currencies (JPY, KRW, etc.) use the unit directly.
 */
final class Money
{
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    private function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {}

    public static function of(int $amount, string $currency): self
    {
        return new self($amount, strtoupper($currency));
    }

    public static function fromDecimal(string|float $decimal, string $currency): self
    {
        $currency = strtoupper($currency);

        if (self::isZeroDecimal($currency)) {
            return new self((int) round((float) $decimal), $currency);
        }

        // Multiply by 100 and round to avoid float imprecision
        $amount = (int) round((float) $decimal * 100);

        return new self($amount, $currency);
    }

    public static function zero(string $currency): self
    {
        return new self(0, strtoupper($currency));
    }

    public function add(Money $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->amount + $other->amount, $this->currency);
    }

    public function subtract(Money $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->amount - $other->amount, $this->currency);
    }

    public function multiply(int|float $factor): self
    {
        $result = (int) round($this->amount * $factor);

        if (abs($result) > PHP_INT_MAX / 2) {
            throw new OverflowException("Multiplication result overflows integer range.");
        }

        return new self($result, $this->currency);
    }

    /**
     * Splits this amount by ratios without losing cents.
     * Foemmel's algorithm: distribute remainder one cent at a time.
     *
     * @param  int[]  $ratios
     * @return Money[]
     */
    public function allocate(array $ratios): array
    {
        if (empty($ratios)) {
            throw new InvalidArgumentException("Cannot allocate with empty ratios.");
        }

        $total = array_sum($ratios);
        $remainder = $this->amount;
        $results = [];

        foreach ($ratios as $ratio) {
            $share = (int) floor($this->amount * $ratio / $total);
            $results[] = $share;
            $remainder -= $share;
        }

        // Distribute the remainder, one unit at a time, to the largest shares first
        arsort($ratios);
        foreach (array_keys($ratios) as $index) {
            if ($remainder <= 0) {
                break;
            }
            $results[$index]++;
            $remainder--;
        }

        return array_map(fn (int $amount) => new self($amount, $this->currency), $results);
    }

    public function convertTo(string $targetCurrency, float $exchangeRate): self
    {
        $targetCurrency = strtoupper($targetCurrency);
        $result = (int) round($this->amount * $exchangeRate);
        return new self($result, $targetCurrency);
    }

    public function equals(Money $other): bool
    {
        return $this->amount === $other->amount && $this->currency === $other->currency;
    }

    public function greaterThan(Money $other): bool
    {
        $this->assertSameCurrency($other);
        return $this->amount > $other->amount;
    }

    public function lessThan(Money $other): bool
    {
        $this->assertSameCurrency($other);
        return $this->amount < $other->amount;
    }

    public function greaterThanOrEqual(Money $other): bool
    {
        $this->assertSameCurrency($other);
        return $this->amount >= $other->amount;
    }

    public function lessThanOrEqual(Money $other): bool
    {
        $this->assertSameCurrency($other);
        return $this->amount <= $other->amount;
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function absolute(): self
    {
        return new self(abs($this->amount), $this->currency);
    }

    public function formatDecimal(): string
    {
        if (self::isZeroDecimal($this->currency)) {
            return (string) $this->amount;
        }

        return number_format($this->amount / 100, 2, '.', '');
    }

    public function toArray(): array
    {
        return [
            'amount' => $this->amount,
            'currency' => strtolower($this->currency),
        ];
    }

    public function __toString(): string
    {
        return $this->currency . ' ' . $this->formatDecimal();
    }

    public static function isZeroDecimal(string $currency): bool
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL_CURRENCIES, true);
    }

    private function assertSameCurrency(Money $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new CurrencyMismatchException($this->currency, $other->currency);
        }
    }
}

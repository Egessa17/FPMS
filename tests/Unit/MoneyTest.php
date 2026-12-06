<?php

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_exact_arithmetic_and_json_strings(): void
    {
        $this->assertSame('0.30', Money::from('0.1')->add(Money::from('0.2'))->amount);
        $this->assertSame('-0.01', Money::from('0')->subtract(Money::from('0.01'))->amount);
        $this->assertSame('"9999999999999999.99"', json_encode(Money::from('9999999999999999.99')));
    }

    #[DataProvider('invalidAmounts')]
    public function test_rejects_ambiguous_or_inexact_inputs(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::from($value);
    }

    public static function invalidAmounts(): array
    {
        return [[0.1], [100], ['1.001'], ['1e3'], [' 1'], ['01'], ['10000000000000000'], [null]];
    }

    public function test_detects_overflow(): void
    {
        $this->expectException(OverflowException::class);
        Money::from('9999999999999999.99')->add(Money::from('0.01'));
    }
}

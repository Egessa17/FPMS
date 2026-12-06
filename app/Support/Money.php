<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use OverflowException;

/** Exact NUMERIC(18,2) arithmetic. No implicit rounding or float inputs. */
final readonly class Money implements \JsonSerializable
{
    private function __construct(public string $amount) {}

    public static function from(mixed $amount): self
    {
        if (! is_string($amount) || ! preg_match('/^-?(?:0|[1-9]\d{0,15})(?:\.\d{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Money must be a decimal string with at most 16 integer and 2 decimal digits.');
        }

        return new self(bcadd($amount, '0', 2));
    }

    public function add(self $other): self
    {
        return self::checked(bcadd($this->amount, $other->amount, 2));
    }

    public function subtract(self $other): self
    {
        return self::checked(bcsub($this->amount, $other->amount, 2));
    }

    private static function checked(string $amount): self
    {
        if (bccomp($amount, '9999999999999999.99', 2) > 0 || bccomp($amount, '-9999999999999999.99', 2) < 0) {
            throw new OverflowException('Amount exceeds NUMERIC(18,2).');
        }

        return self::from($amount);
    }

    public function jsonSerialize(): string
    {
        return $this->amount;
    }
}

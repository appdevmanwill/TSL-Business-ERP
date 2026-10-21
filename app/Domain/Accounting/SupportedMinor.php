<?php

namespace App\Domain\Accounting;

use App\Exceptions\FinancialRangeException;
use App\Services\Money;

/** Enforce the declared minor-unit range before aggregate casts or JSON transport. */
final class SupportedMinor
{
    public static function amount(mixed $value): int
    {
        if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/D', $value))) {
            throw new FinancialRangeException;
        }
        $digits = ltrim(ltrim((string) $value, '-'), '0');
        $maximum = (string) Money::MAX_MINOR;
        if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            throw new FinancialRangeException;
        }

        return (int) $value;
    }

    public static function sum(iterable $values): int
    {
        $total = 0;
        foreach ($values as $value) {
            // Each operand is bounded first, so the addition also fits a PHP integer.
            $total = self::amount($total + self::amount($value));
        }

        return $total;
    }

    public static function difference(mixed $left, mixed $right): int
    {
        return self::sum([self::amount($left), -self::amount($right)]);
    }
}

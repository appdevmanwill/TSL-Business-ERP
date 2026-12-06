<?php

namespace App\Support;

use App\Domain\Accounting\SupportedMinor;

final class UnsignedDecimalSum
{
    public static function add(string $sum, int $value): string
    {
        SupportedMinor::amount($value);
        if ($value < 0) {
            throw new \DomainException('Register aggregate operands must be nonnegative.');
        }$right = (string) $value;
        $i = strlen($sum) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $out = '';
        while ($i >= 0 || $j >= 0 || $carry) {
            $digit = ($i >= 0 ? (int) $sum[$i--] : 0) + ($j >= 0 ? (int) $right[$j--] : 0) + $carry;
            $out = ($digit % 10).$out;
            $carry = intdiv($digit, 10);
        }

        return $out;
    }
}

<?php

namespace App\Services;

use DomainException;

/** Exact decimal arithmetic; financial calculations do not use binary floating point. */
final class Money
{
    public const MAX_MINOR = 9007199254740991;

    public static function fromDecimal(string|int|float $value, int $scale = 2): int
    {
        if ($scale < 0 || $scale > 8) {
            throw new DomainException('Unsupported monetary precision.');
        }
        [$negative, $digits, $places] = self::decimal($value);

        return self::bounded(self::rescale($digits, $places, $scale), $negative);
    }

    public static function toDecimal(int $minor, int $scale = 2): string
    {
        if ($scale < 0 || $scale > 8 || abs($minor) > self::MAX_MINOR) {
            throw new DomainException('Unsupported monetary value.');
        }
        $digits = str_pad((string) abs($minor), $scale + 1, '0', STR_PAD_LEFT);

        return ($minor < 0 ? '-' : '').($scale === 0 ? $digits : substr($digits, 0, -$scale).'.'.substr($digits, -$scale));
    }

    public static function baseAmount(int $minor, string|float $rate): int
    {
        self::assertPositiveRate($rate);

        return self::multiply($minor, $rate);
    }

    public static function multiply(int $minor, string|int|float $factor): int
    {
        if (abs($minor) > self::MAX_MINOR) {
            throw new DomainException('Monetary value exceeds the supported range.');
        }
        [$negative, $digits, $places] = self::decimal($factor);
        $product = self::product((string) abs($minor), $digits);

        return self::bounded(self::rescale($product, $places, 0), ($minor < 0) !== $negative);
    }

    /** Round one proportional share; the final remaining share exhausts carrying value. */
    public static function proportion(int $minor, int $numerator, int $denominator): int
    {
        if ($minor < 0 || $minor > self::MAX_MINOR || $numerator < 0 || $denominator <= 0 || $numerator > $denominator || $denominator > self::MAX_MINOR) {
            throw new DomainException('Invalid monetary allocation ratio.');
        }
        $product = self::product((string) $minor, (string) $numerator);
        $quotient = '';
        $remainder = 0;
        foreach (str_split($product) as $digit) {
            $remainder = $remainder * 10 + (int) $digit;
            $quotient .= (string) intdiv($remainder, $denominator);
            $remainder %= $denominator;
        }
        $result = self::bounded(ltrim($quotient, '0') ?: '0', false);

        return $result + ($remainder >= intdiv($denominator, 2) + ($denominator % 2) ? 1 : 0);
    }

    public static function assertCurrencyRate(string $base, string $currency, string|float|int $rate): void
    {
        if (! in_array($currency, ['NGN', 'USD', 'GBP', 'EUR', 'CAD', 'AUD', 'GHS', 'ZAR', 'KES', 'EGP', 'CHF'], true)) {
            throw new DomainException('Choose a supported two-decimal currency: NGN, USD, GBP, EUR, CAD, AUD, GHS, ZAR, KES, EGP or CHF.');
        }
        self::assertPositiveRate($rate);
        if ($currency === $base && self::fromDecimal($rate, 8) !== 100000000) {
            throw new DomainException('The functional currency exchange rate must be one.');
        }
    }

    private static function assertPositiveRate(string|float|int $rate): void
    {
        [$negative, $digits, $places] = self::decimal($rate);
        if ($negative || $digits === '0' || $places > 8 || strlen($digits) - $places > 10) {
            throw new DomainException('Exchange rate must be positive with at most eight decimal places.');
        }
    }

    /** @return array{bool,string,int} */
    private static function decimal(string|int|float $value): array
    {
        $text = trim((string) $value);
        if (! preg_match('/^([+-]?)(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?$/D', $text, $match)) {
            throw new DomainException('Enter a valid decimal amount without scientific notation.');
        }
        $fraction = $match[3] ?? '';
        if (strlen($text) > 80 || strlen($fraction) > 16) {
            throw new DomainException('Decimal value exceeds supported precision.');
        }
        $digits = ltrim(str_replace(',', '', $match[2]).$fraction, '0') ?: '0';

        return [$match[1] === '-', $digits, strlen($fraction)];
    }

    private static function rescale(string $digits, int $from, int $to): string
    {
        if ($from <= $to) {
            return $digits.str_repeat('0', $to - $from);
        }
        $digits = str_pad($digits, $from + 1, '0', STR_PAD_LEFT);
        $drop = $from - $to;
        $roundUp = (int) $digits[strlen($digits) - $drop] >= 5;
        $kept = ltrim(substr($digits, 0, -$drop), '0') ?: '0';
        if ($roundUp) {
            $carry = 1;
            for ($i = strlen($kept) - 1; $i >= 0 && $carry; $i--) {
                $next = (int) $kept[$i] + 1;
                $kept[$i] = (string) ($next % 10);
                $carry = intdiv($next, 10);
            }
            if ($carry) {
                $kept = '1'.$kept;
            }
        }

        return $kept;
    }

    private static function product(string $left, string $right): string
    {
        $result = array_fill(0, strlen($left) + strlen($right), 0);
        for ($i = strlen($left) - 1; $i >= 0; $i--) {
            for ($j = strlen($right) - 1; $j >= 0; $j--) {
                $slot = $i + $j + 1;
                $sum = (int) $left[$i] * (int) $right[$j] + $result[$slot];
                $result[$slot] = $sum % 10;
                $result[$slot - 1] += intdiv($sum, 10);
            }
        }

        return ltrim(implode('', $result), '0') ?: '0';
    }

    private static function bounded(string $digits, bool $negative): int
    {
        $digits = ltrim($digits, '0') ?: '0';
        $maximum = (string) self::MAX_MINOR;
        if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            throw new DomainException('Monetary value exceeds the supported range.');
        }

        return ($negative ? -1 : 1) * (int) $digits;
    }
}

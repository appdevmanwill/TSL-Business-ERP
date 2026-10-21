<?php

namespace Tests\Unit;

use App\Domain\Accounting\SupportedMinor;
use App\Exceptions\FinancialRangeException;
use App\Services\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportedMinorTest extends TestCase
{
    public function test_exact_signed_boundaries_and_cancellation_remain_supported(): void
    {
        self::assertSame(Money::MAX_MINOR, SupportedMinor::amount((string) Money::MAX_MINOR));
        self::assertSame(-Money::MAX_MINOR, SupportedMinor::amount('-'.Money::MAX_MINOR));
        self::assertSame(0, SupportedMinor::amount('-000'));
        self::assertSame(2, SupportedMinor::sum([Money::MAX_MINOR, -Money::MAX_MINOR, 2]));
        self::assertSame(Money::MAX_MINOR - 1, SupportedMinor::difference(Money::MAX_MINOR, 1));
    }

    #[DataProvider('unsupportedValues')]
    public function test_unsupported_values_are_refused_before_casting(mixed $value): void
    {
        $this->expectException(FinancialRangeException::class);
        $this->expectExceptionMessage(FinancialRangeException::MESSAGE);
        SupportedMinor::amount($value);
    }

    public static function unsupportedValues(): array
    {
        return [['9007199254740992'], ['-9007199254740992'], ['922337203685477580800'],
            [PHP_INT_MAX], [PHP_INT_MIN], [1.5], [INF], [null], [true], ['1e2'], ['1.00']];
    }

    public function test_repeated_valid_values_cannot_overflow_the_supported_aggregate(): void
    {
        $this->expectException(FinancialRangeException::class);
        SupportedMinor::sum([Money::MAX_MINOR, 1]);
    }

    public function test_difference_of_individually_valid_operands_is_checked(): void
    {
        $this->expectException(FinancialRangeException::class);
        SupportedMinor::difference(Money::MAX_MINOR, -Money::MAX_MINOR);
    }
}

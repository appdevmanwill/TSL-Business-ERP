<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;

/** Contractual ACT/365 schedule with an effective annual rate and rounded minor-unit journal amounts. */
final class LeaseSchedule
{
    private const SCALE = 24;

    /** @param array<string,int> $payments Unpaid fixed payments keyed by due date, earliest first. */
    public static function build(string $commencement, string $percent, array $payments): array
    {
        $dates = [$commencement, ...array_keys($payments)];
        $cash = [0, ...array_values($payments)];
        $future = BigDecimal::zero();
        $values = [count($payments) => 0];
        $rate = self::dailyFactor($percent);
        for ($i = count($payments); $i > 0; $i--) {
            $days = self::days($dates[$i - 1], $dates[$i]);
            if ($days <= 0) {
                throw new DomainException('Lease payment dates must follow commencement and each other.');
            }
            $future = $future->plus($cash[$i])->dividedBy(self::pow($rate, $days), self::SCALE, RoundingMode::HalfUp);
            $values[$i - 1] = self::minor($future);
        }
        $rows = [];
        $interestOwed = 0;
        for ($i = 1; $i < count($dates); $i++) {
            $interest = SupportedMinor::sum([$values[$i], $cash[$i], -$values[$i - 1]]);
            if ($interest < 0) {
                throw new DomainException('The discounted lease instalments do not reconcile.');
            }
            $interestOwed = SupportedMinor::sum([$interestOwed, $interest]);
            $interestPaid = min($cash[$i], $interestOwed);
            $interestOwed -= $interestPaid;
            $rows[] = ['due_on' => $dates[$i], 'payment_minor' => $cash[$i], 'opening_minor' => $values[$i - 1],
                'interest_minor' => $interest, 'closing_minor' => $values[$i], 'cash_interest_minor' => $interestPaid];
        }

        return ['initial_liability_minor' => $values[0], 'periods' => $rows];
    }

    public static function interestThrough(string $commencement, string $percent, array $periods, string $through): int
    {
        $total = 0;
        $prior = $commencement;
        foreach ($periods as $row) {
            $due = $row['due_on'];
            $interest = (int) $row['interest_minor'];
            if ($through >= $due) {
                $total = SupportedMinor::sum([$total, $interest]);
                $prior = $due;

                continue;
            }
            if ($through > $prior && $interest > 0) {
                $rate = self::dailyFactor($percent);
                $portion = self::pow($rate, self::days($prior, $through))->minus(1);
                $entire = self::pow($rate, self::days($prior, $due))->minus(1);
                $total = SupportedMinor::sum([$total, self::minor($portion->multipliedBy($interest)
                    ->dividedBy($entire, self::SCALE, RoundingMode::HalfUp))]);
            }
            break;
        }

        return $total;
    }

    public static function depreciationThrough(int $cost, string $starts, string $expires, string $through): int
    {
        $elapsed = CarbonImmutable::parse($through)->addDay()->toDateString();
        $used = max(0, self::days($starts, min($expires, $elapsed)));

        return Money::proportion($cost, $used, self::days($starts, $expires));
    }

    private static function dailyFactor(string $percent): BigDecimal
    {
        $annual = BigDecimal::one()->plus(BigDecimal::of($percent)->dividedBy(100, 8, RoundingMode::HalfUp));
        if ($annual->compareTo(1) === 0) {
            return $annual;
        }
        $one = 10000000000000000;
        $low = $one;
        $high = 10100000000000000;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            $candidate = BigDecimal::ofUnscaledValue($middle, 16);
            if (self::pow($candidate, 365)->compareTo($annual) <= 0) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return BigDecimal::ofUnscaledValue($low, 16);
    }

    private static function pow(BigDecimal $factor, int $days): BigDecimal
    {
        $result = BigDecimal::one();
        while ($days > 0) {
            if ($days % 2 === 1) {
                $result = $result->multipliedBy($factor)->toScale(self::SCALE, RoundingMode::HalfUp);
            }
            $days = intdiv($days, 2);
            if ($days > 0) {
                $factor = $factor->multipliedBy($factor)->toScale(self::SCALE, RoundingMode::HalfUp);
            }
        }

        return $result;
    }

    private static function minor(BigDecimal $value): int
    {
        return SupportedMinor::amount($value->toScale(0, RoundingMode::HalfUp)->__toString());
    }

    private static function days(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to), false);
    }
}

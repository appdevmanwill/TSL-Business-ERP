<?php

namespace App\Domain\Accounting;

use DomainException;

final class LedgerInvariant
{
    public static function assertBalanced(array $lines): array
    {
        if (count($lines) < 2 || count($lines) > 10000) {
            throw new DomainException('A journal requires between two and 10,000 lines.');
        }
        $debit = $credit = 0;
        foreach ($lines as $line) {
            $d = $line['debit_minor'] ?? 0;
            $c = $line['credit_minor'] ?? 0;
            if (! is_int($d) || ! is_int($c) || $d < 0 || $c < 0 || ($d > 0) === ($c > 0)) {
                throw new DomainException('Each line requires integer minor units and exactly one positive debit or credit.');
            }
            if ($d > PHP_INT_MAX - $debit || $c > PHP_INT_MAX - $credit) {
                throw new DomainException('Journal total exceeds the supported integer range.');
            }
            $debit += $d;
            $credit += $c;
        }
        if ($debit !== $credit) {
            throw new DomainException("Journal imbalance: {$debit} debit vs {$credit} credit.");
        }

        return ['debit_minor' => $debit, 'credit_minor' => $credit];
    }
}

<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use DomainException;

final class DeferredTaxSchedule
{
    public const ATTRIBUTIONS = ['expense', 'oci', 'equity'];

    public static function measure(array $item): array
    {
        $book = SupportedMinor::amount($item['book_minor']);
        $tax = SupportedMinor::amount($item['tax_basis_minor']);
        $kind = $item['kind'];
        $carryForward = in_array($kind, ['loss', 'credit'], true);
        if ($book < 0 || ($carryForward && ($book !== 0 || $tax < 0))) {
            throw new DomainException('Use a nonnegative book carrying amount or an eligible carry-forward amount.');
        }
        $difference = match ($kind) {
            'asset' => SupportedMinor::difference($book, $tax),
            'liability' => SupportedMinor::difference($tax, $book),
            'loss', 'credit' => -$tax,
        };
        $rate = Money::fromDecimal($item['rate_percent'], 6);
        if ($rate < 0 || $rate > 100000000 || ($kind === 'credit' && $rate !== 100000000)) {
            throw new DomainException('Use a rate between zero and 100 percent. Unused tax credits already represent tax amounts.');
        }
        $basis = $item['recognized_basis_minor'] ?? null;
        $exception = $item['exception'] ?? false;
        if ($exception || $difference < 0) {
            if ($basis === null || $basis < 0 || $basis > abs($difference) || ($exception && $basis !== 0)
                || mb_strlen(trim($item['recognition_reference'] ?? '')) < 8) {
                throw new DomainException('Record the recoverable amount or documented exception and supporting evidence for each applicable item.');
            }
        } else {
            if ($basis !== null && $basis !== $difference) {
                throw new DomainException('A taxable difference uses its full amount unless a reviewed exception applies.');
            }
            $basis = $difference;
        }
        $value = Money::proportion($basis, $rate, 100000000);
        $potential = Money::proportion(abs($difference), $rate, 100000000);

        return [
            'difference_minor' => $difference, 'recognized_basis_minor' => $basis, 'asset_minor' => $difference < 0 ? $value : 0,
            'liability_minor' => $difference > 0 ? $value : 0, 'unrecognized_minor' => SupportedMinor::difference($potential, $value),
        ];
    }

    public static function totals(iterable $items): array
    {
        $totals = array_fill_keys(self::ATTRIBUTIONS, ['asset' => 0, 'liability' => 0, 'unrecognized' => 0]);
        foreach ($items as $item) {
            foreach (['asset', 'liability', 'unrecognized'] as $field) {
                $group = $item['attribution'];
                $totals[$group][$field] = SupportedMinor::sum([$totals[$group][$field], $item[$field.'_minor']]);
            }
        }

        return $totals;
    }

    public static function journal(array $previous, array $target, array $accounts): array
    {
        $signed = ['asset' => 0, 'liability' => 0];
        foreach (self::ATTRIBUTIONS as $group) {
            $asset = SupportedMinor::difference($target[$group]['asset'], $previous[$group]['asset']);
            $liability = SupportedMinor::difference($target[$group]['liability'], $previous[$group]['liability']);
            $signed['asset'] = SupportedMinor::sum([$signed['asset'], $asset]);
            $signed['liability'] = SupportedMinor::difference($signed['liability'], $liability);
            $signed[$group] = SupportedMinor::difference($liability, $asset);
        }
        $lines = [];
        foreach ($signed as $kind => $amount) {
            if ($amount === 0) {
                continue;
            }
            if (! ($accounts[$kind.'_account_id'] ?? null)) {
                throw new DomainException('Choose the deferred tax control or presentation account for each movement.');
            }
            $lines[] = ['account_id' => (int) $accounts[$kind.'_account_id'], 'debit_minor' => max(0, $amount), 'credit_minor' => max(0, -$amount)];
        }

        return $lines;
    }
}

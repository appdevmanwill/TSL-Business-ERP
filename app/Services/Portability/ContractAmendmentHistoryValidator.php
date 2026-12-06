<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\Money;
use DomainException;

final class ContractAmendmentHistoryValidator
{
    public function check(array $amendments, array $linesByAmendment, array $contracts, array $obligations): array
    {
        $linesByReference = [];
        foreach ($obligations as $lines) {
            foreach ($lines as $line) {
                $linesByReference[$line['ref']] = $line;
            }
        }
        $expectedMovements = [];
        $additions = [];
        $closed = [];
        uksort($amendments, 'strnatcmp');
        foreach ($amendments as $ref => $amendment) {
            $contractRef = $amendment['service_contract_id'] ?? '';
            $contract = $contracts[$contractRef] ?? [];
            $kind = $amendment['kind'] ?? '';
            $approved = ($amendment['status'] ?? null) === 'approved';
            $decided = in_array($amendment['status'] ?? null, ['approved', 'declined'], true);
            $result = $amendment['result_contract_id'] ?? null;
            $lines = $linesByAmendment[$ref] ?? [];
            if (! $contract || ! in_array($kind, ['catch_up', 'prospective', 'separate'], true)
                || ! in_array($amendment['status'] ?? null, ['approved', 'pending', 'declined'], true)
                || $lines === [] || ($amendment['effective_on'] ?? '') < $contract['agreed_on']
                || ! isset($amendment['prepared_by'], $amendment['before_price_minor'], $amendment['before_earned_minor'], $amendment['before_billed_minor'])
                || $decided !== isset($amendment['reviewed_by']) || $approved !== isset($result)
                || $decided !== isset($amendment['reviewed_at']) || $amendment['prepared_by'] === ($amendment['reviewed_by'] ?? null)
                || $amendment['before_price_minor'] <= 0 || min($amendment['before_earned_minor'], $amendment['before_billed_minor']) < 0
                || max($amendment['before_earned_minor'], $amendment['before_billed_minor']) > $amendment['before_price_minor']) {
                $this->fail();
            }
            if ($approved && $kind === 'separate') {
                $addition = $contracts[$result] ?? [];
                if (($addition['parent_contract_id'] ?? null) !== $contractRef || isset($additions[$result])
                    || $addition['project_id'] !== $contract['project_id'] || $addition['customer_id'] !== $contract['customer_id']
                    || $addition['agreed_on'] !== $amendment['effective_on']) {
                    $this->fail();
                }
                $additions[$result] = true;
            } elseif ($approved && $result !== $contractRef) {
                $this->fail();
            }

            $price = $kind === 'separate' ? 0 : $amendment['before_price_minor'];
            $delta = 0;
            $seen = [];
            foreach ($lines as $line) {
                $op = $line['operation'] ?? '';
                $target = $line['contract_obligation_id'] ?? null;
                $obligation = $linesByReference[$target] ?? [];
                $allowed = match ($kind) {
                    'catch_up' => ['reprice'], 'prospective' => ['retire', 'add'], default => ['add'],
                };
                if (! in_array($op, $allowed, true) || ! isset($line['price_minor']) || $line['price_minor'] < 0
                    || ($target && isset($seen[$target]))) {
                    $this->fail();
                }
                if ($target) {
                    $seen[$target] = true;
                }
                if ($op === 'add') {
                    if ($line['price_minor'] === 0 || $approved !== isset($target)
                        || ($approved && ($obligation['service_contract_id'] ?? null) !== $result)) {
                        $this->fail();
                    }
                    $price = SupportedMinor::sum([$price, $line['price_minor']]);

                    continue;
                }
                if (($obligation['service_contract_id'] ?? null) !== $contractRef
                    || ! isset($line['before_price_minor'], $line['before_earned_minor'], $line['earned_bps'])
                    || $line['earned_bps'] < 0 || $line['earned_bps'] > 10000
                    || Money::proportion($line['before_price_minor'], $line['earned_bps'], 10000) !== $line['before_earned_minor']) {
                    $this->fail();
                }
                if ($op === 'retire') {
                    if ($line['price_minor'] !== $line['before_earned_minor']
                        || ($approved && (($obligation['closed_on'] ?? null) !== $amendment['effective_on'] || isset($closed[$target])))) {
                        $this->fail();
                    }
                    if ($approved) {
                        $closed[$target] = true;
                    }
                } else {
                    $delta = SupportedMinor::sum([$delta, Money::proportion($line['price_minor'], $line['earned_bps'], 10000), -$line['before_earned_minor']]);
                }
                $price = SupportedMinor::sum([$price, $line['price_minor'], -$line['before_price_minor']]);
            }
            if ($price <= 0 || $price !== ($amendment['result_price_minor'] ?? null) || $delta !== ($amendment['adjustment_minor'] ?? null)
                || ($kind !== 'separate' && max($amendment['before_billed_minor'], $amendment['before_earned_minor'] + $delta) > $price)) {
                $this->fail();
            }
            if ($approved && $delta !== 0) {
                $before = $amendment['before_earned_minor'] - $amendment['before_billed_minor'];
                $after = $before + $delta;
                $expectedMovements[$ref] = ['service_contract_id' => $contractRef, 'posting_on' => $amendment['effective_on'], 'amount_minor' => $delta,
                    'asset_delta_minor' => max($after, 0) - max($before, 0), 'liability_delta_minor' => max(-$after, 0) - max(-$before, 0)];
            }
        }
        foreach ($contracts as $ref => $contract) {
            if (isset($contract['parent_contract_id']) && ! isset($additions[$ref])) {
                $this->fail();
            }
        }
        foreach ($linesByReference as $ref => $line) {
            if (isset($line['closed_on']) && ! isset($closed[$ref])) {
                $this->fail();
            }
        }

        return $expectedMovements;
    }

    private function fail(): never
    {
        throw new DomainException('Recorded service contract amendments do not reconcile to the approved agreement and obligation changes.');
    }
}

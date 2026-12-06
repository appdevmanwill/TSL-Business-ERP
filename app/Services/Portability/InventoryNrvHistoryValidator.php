<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Models\InventoryNrvReview;
use App\Services\Money;
use DomainException;

final class InventoryNrvHistoryValidator
{
    public const ENTITIES = ['inventory_accounting_policies', 'inventory_nrv_reviews', 'inventory_valuations', 'inventory_cost_lots',
        'products', 'inventory_operations', 'inventory_serials', 'inventory_identified_units', 'inventory_identified_amounts'];

    public function check(array $history): void
    {
        $reviews = $history['inventory_nrv_reviews'] ?? [];
        $valuations = $history['inventory_valuations'] ?? [];
        $journals = $history['journal_entries'] ?? [];
        $specific = array_filter($history['products'] ?? [], fn ($product) => ! empty($product['specific_costing']));
        if ($specific === [] && empty($history['inventory_identified_units']) && empty($history['inventory_identified_amounts'])
            && $reviews === [] && $journals === [] && ! array_filter($valuations, fn ($row) => $row['kind'] === 'nrv_review' || ($row['allowance_minor'] ?? 0) !== 0)) {
            return;
        }
        $individualBases = app(InventoryIdentifiedHistoryValidator::class)->check($history, $specific);
        $policies = $history['inventory_accounting_policies'] ?? [];
        $policy = reset($policies);
        if (count($policies) !== 1 || ! in_array($policy['method'] ?? null, ['fifo', 'weighted_average'], true)
            || ! isset($policy['effective_on'], $policy['inventory_account_id'], $policy['variance_account_id'])) {
            throw new DomainException('Inventory write-downs require their recorded stock accounting policy.');
        }

        $posted = [];
        foreach ($reviews as $review) {
            $this->assertReview($review, $policy, isset($specific[$review['product_id']]));
            if ($review['status'] === 'posted') {
                $ref = $review['inventory_valuation_id'];
                if (isset($posted[$ref])) {
                    throw new DomainException('An inventory valuation has more than one recorded write-down review.');
                }
                $posted[$ref] = $review;
            }
        }

        uksort($valuations, 'strnatcmp');
        $stock = $used = [];
        foreach ($valuations as $ref => $valuation) {
            $sku = $valuation['product_id'];
            $before = $stock[$sku] ?? ['quantity_units' => 0, 'gross_minor' => 0, 'allowance_minor' => 0];
            $allowance = $valuation['allowance_minor'] ?? 0;
            $quantity = $valuation['quantity_units'];
            $gross = $valuation['value_minor'];
            if ($valuation['kind'] === 'nrv_review' || isset($posted[$ref])) {
                $review = $posted[$ref] ?? null;
                $basis = isset($specific[$sku]) ? ($individualBases[$ref] ?? []) : $before;
                if (! $review || $valuation['kind'] !== 'nrv_review' || isset($valuation['inventory_operation_id'])
                    || $quantity !== 0 || $gross !== 0 || $review['product_id'] !== $sku || $review['assessed_on'] !== $valuation['entry_date']
                    || $review['quantity_units'] !== ($basis['quantity_units'] ?? null) || $review['gross_minor'] !== ($basis['gross_minor'] ?? null)
                    || ($review['serial_number'] ?? null) !== ($basis['serial_number'] ?? null)
                    || $review['prior_allowance_minor'] !== ($basis['allowance_minor'] ?? null)
                    || $allowance !== $review['allowance_minor'] - $review['prior_allowance_minor']) {
                    throw new DomainException('An inventory write-down review does not reconcile to the recorded valuation basis.');
                }
                $this->assertJournal($policy, $review, $valuation, $allowance, $journals, $history['journal_lines'] ?? [], $used);
                unset($posted[$ref]);
            } elseif (($gross >= 0 && ($allowance < 0 || $allowance > $gross)) || ($gross < 0 && ($allowance > 0 || $allowance < $gross))) {
                throw new DomainException('A stock movement has an allowance outside its recorded gross cost.');
            }
            $stock[$sku] = ['quantity_units' => SupportedMinor::sum([$before['quantity_units'], $quantity]),
                'gross_minor' => SupportedMinor::sum([$before['gross_minor'], $gross]),
                'allowance_minor' => SupportedMinor::sum([$before['allowance_minor'], $allowance])];
            $current = $stock[$sku];
            if (min($current) < 0 || $current['allowance_minor'] > $current['gross_minor']
                || ($current['quantity_units'] === 0 && $current['gross_minor'] !== 0)) {
                throw new DomainException('Inventory quantities, gross cost and allowance do not reconcile.');
            }
        }
        if ($posted !== [] || array_diff_key($journals, $used) !== []) {
            throw new DomainException('An inventory write-down lacks its linked valuation or journal.');
        }
        if ($policy['method'] === 'fifo') {
            $this->assertLots($history['inventory_cost_lots'] ?? [], array_diff_key($stock, $specific));
        }
    }

    private function assertReview(array $review, array $policy, bool $specific): void
    {
        foreach (InventoryNrvReview::AMOUNTS as $field) {
            if (! is_int($review[$field] ?? null) || $review[$field] < 0) {
                throw new DomainException('An inventory write-down contains invalid reviewed amounts.');
            }
        }
        $status = $review['status'] ?? null;
        $delta = $review['allowance_minor'] - $review['prior_allowance_minor'];
        if (! in_array($status, ['pending', 'posted', 'declined'], true) || ! isset($review['product_id'], $review['prepared_by'], $review['assessed_on'])
            || $review['assessed_on'] < $policy['effective_on'] || ($status === 'posted') !== isset($review['inventory_valuation_id'])
            || ($status !== 'pending') !== isset($review['reviewed_by']) || ($status !== 'pending') !== isset($review['reviewed_at'])
            || $review['prepared_by'] === ($review['reviewed_by'] ?? null) || $review['quantity_units'] < 1
            || $specific !== ! empty($review['serial_number']) || ($specific && $review['quantity_units'] !== 10000)
            || $review['allowance_minor'] > $review['gross_minor'] || $review['prior_allowance_minor'] > $review['gross_minor']
            || $review['reversal_minor'] > $review['prior_allowance_minor'] || $review['write_down_minor'] > $review['allowance_minor']
            || $delta !== $review['write_down_minor'] - $review['reversal_minor']) {
            throw new DomainException('An inventory write-down has inconsistent review status or amounts.');
        }
        if ($specific || $policy['method'] === 'weighted_average') {
            $nrv = max(0, $review['selling_price_minor'] - $review['completion_cost_minor'] - $review['selling_cost_minor']);
            $expected = max(0, $review['gross_minor'] - Money::multiply($nrv, Money::toDecimal($review['quantity_units'], 4)));
            if ($review['allowance_minor'] !== $expected || $review['write_down_minor'] !== max(0, $delta) || $review['reversal_minor'] !== max(0, -$delta)) {
                throw new DomainException('Recorded stock cost and net realisable value do not reconcile.');
            }
        }
    }

    private function assertJournal(array $policy, array $review, array $valuation, int $delta, array $entries, array $lines, array &$used): void
    {
        $ref = $valuation['journal_entry_id'] ?? null;
        $offset = $valuation['offset_account_id'] ?? null;
        if ($delta === 0 && $ref === null && $offset === null) {
            return;
        }
        $entry = $entries[$ref] ?? [];
        $recorded = $lines[$ref] ?? [];
        $inventory = $policy['inventory_account_id'];
        $variance = $policy['variance_account_id'];
        $actual = [];
        foreach ($recorded as $line) {
            $actual[$line['account_id']] = $line['debit_minor'] - $line['credit_minor'];
        }
        if ($delta === 0 || isset($used[$ref]) || $offset !== $variance || ($entry['status'] ?? null) !== 'posted'
            || ($entry['source_id'] ?? null) !== $review['ref'] || ($entry['entry_date'] ?? null) !== $review['assessed_on']
            || count($recorded) !== 2 || ($actual[$inventory] ?? null) !== -$delta || ($actual[$variance] ?? null) !== $delta) {
            throw new DomainException('An inventory write-down journal does not reconcile to the recorded source and accounts.');
        }
        $used[$ref] = true;
    }

    private function assertLots(array $lots, array $stock): void
    {
        foreach ($lots as $lot) {
            $sku = $lot['product_id'];
            $allowance = $lot['remaining_allowance_minor'] ?? 0;
            if (! isset($stock[$sku]) || $allowance < 0 || $allowance > $lot['remaining_minor'] || $lot['remaining_units'] < 0
                || ($lot['remaining_units'] === 0 && $lot['remaining_minor'] !== 0)) {
                throw new DomainException('An inventory FIFO lot has an invalid remaining cost or allowance.');
            }
            $stock[$sku]['quantity_units'] -= $lot['remaining_units'];
            $stock[$sku]['gross_minor'] -= $lot['remaining_minor'];
            $stock[$sku]['allowance_minor'] -= $allowance;
        }
        foreach ($stock as $balance) {
            if (array_filter($balance) !== []) {
                throw new DomainException('FIFO lots do not reconcile to inventory quantities, gross cost and allowance.');
            }
        }
    }
}

<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\InventoryIdentifiedCosts;
use DomainException;

final class InventoryIdentifiedHistoryValidator
{
    private const ZERO = ['quantity_units' => 0, 'value_minor' => 0, 'allowance_minor' => 0];

    public function check(array $history, array $specific): array
    {
        $operations = $history['inventory_operations'] ?? [];
        $valuations = $history['inventory_valuations'] ?? [];
        $units = $history['inventory_identified_units'] ?? [];
        $amounts = $balances = $identities = $originEvents = $issues = $assessmentBases = $physical = [];
        foreach ($history['inventory_serials'] ?? [] as $serial) {
            $physical[$serial['product_id']][InventoryIdentifiedCosts::serialKey($serial['serial_number'])] = ! empty($serial['warehouse_id']);
        }
        foreach ($units as $ref => $unit) {
            $sku = $unit['product_id'];
            $serial = trim((string) ($unit['serial_number'] ?? ''));
            $key = InventoryIdentifiedCosts::serialKey($serial);
            if (! isset($specific[$sku]) || $serial === '' || isset($identities[$sku][$key])) {
                throw new DomainException('An individually costed unit has an invalid or duplicate SKU and serial.');
            }
            $identities[$sku][$key] = true;
            $balances[$ref] = self::ZERO;
        }
        foreach ($history['inventory_identified_amounts'] ?? [] as $event) {
            $ref = $event['inventory_valuation_id'];
            $unit = $event['inventory_identified_unit_id'];
            if (! isset($valuations[$ref], $units[$unit]) || isset($amounts[$ref][$unit])) {
                throw new DomainException('An individual cost event lacks a unique recorded unit and valuation.');
            }
            $amounts[$ref][$unit] = array_intersect_key($event, self::ZERO);
        }
        uksort($valuations, 'strnatcmp');
        foreach ($valuations as $ref => $valuation) {
            $sku = $valuation['product_id'];
            $summed = self::ZERO;
            $lines = $amounts[$ref] ?? [];
            if (! isset($specific[$sku])) {
                if ($lines !== []) {
                    throw new DomainException('An individual cost event is assigned to a pooled SKU.');
                }

                continue;
            }
            $kind = $valuation['kind'];
            $operationRef = $valuation['inventory_operation_id'] ?? '';
            $operation = $operations[$operationRef] ?? [];
            $serials = array_column($operation['serial_entries'] ?? [], 'serial_number');
            $keys = array_map(InventoryIdentifiedCosts::serialKey(...), $serials);
            $expectedQuantity = match ($kind) {
                'opening', 'receipt', 'adjust_in', 'return' => InventoryIdentifiedCosts::ONE,
                'issue', 'adjust_out', 'supplier_return', 'billed_supplier_return' => -InventoryIdentifiedCosts::ONE,
                'nrv_review' => 0,
                default => throw new DomainException('An individually costed valuation has an unknown movement type.'),
            };
            if ($lines === [] || ($kind === 'nrv_review' && count($lines) !== 1)
                || ($operationRef !== '' && count($lines) !== count($keys))) {
                throw new DomainException('The stock valuation is missing its individual unit costs.');
            }
            foreach ($lines as $unitRef => $amount) {
                $unit = $units[$unitRef];
                $before = $balances[$unitRef];
                if (count($amount) !== count(self::ZERO) || $unit['product_id'] !== $sku || ($amount['quantity_units'] ?? null) !== $expectedQuantity
                    || ($operationRef !== '' && ! in_array(InventoryIdentifiedCosts::serialKey($unit['serial_number']), $keys, true))) {
                    throw new DomainException('The cost event and the individual stock movement do not describe the same unit.');
                }
                if ($expectedQuantity < 0) {
                    if ($before['quantity_units'] !== InventoryIdentifiedCosts::ONE
                        || $amount['value_minor'] !== -$before['value_minor'] || $amount['allowance_minor'] !== -$before['allowance_minor']) {
                        throw new DomainException('Individual dispatch or removal must use that unit’s exact carrying cost.');
                    }
                    if ($kind === 'issue') {
                        $issues[$operationRef][$unitRef] = $before;
                    }
                    if (in_array($kind, ['supplier_return', 'billed_supplier_return'], true)
                        && ($valuations[$unit['origin_valuation_id']]['inventory_operation_id'] ?? null) !== ($operation['source_receipt_operation_id'] ?? null)) {
                        throw new DomainException('An individually costed supplier return must match its original warehouse receipt.');
                    }
                } elseif ($kind === 'return') {
                    $issue = $operation['original_issue_id'] ?? '';
                    if (! isset($issues[$issue][$unitRef]) || $issues[$issue][$unitRef] != $amount) {
                        throw new DomainException('Individual return cost must match that serial on the original dispatch.');
                    }
                    unset($issues[$issue][$unitRef]);
                } elseif ($kind === 'nrv_review') {
                    if ($before['quantity_units'] !== InventoryIdentifiedCosts::ONE || $amount['value_minor'] !== 0) {
                        throw new DomainException('A serial-level assessment requires a valued unit in stock.');
                    }
                    $assessmentBases[$ref] = ['quantity_units' => $before['quantity_units'], 'gross_minor' => $before['value_minor'],
                        'allowance_minor' => $before['allowance_minor'], 'serial_number' => $unit['serial_number']];
                } else {
                    if (isset($originEvents[$unitRef]) || $unit['origin_valuation_id'] !== $ref || $amount['allowance_minor'] !== 0) {
                        throw new DomainException('An individual unit must retain its original opening cost, receipt or count increase.');
                    }
                    $originEvents[$unitRef] = true;
                }
                $after = [];
                foreach (self::ZERO as $field => $zero) {
                    $after[$field] = SupportedMinor::sum([$before[$field], $amount[$field]]);
                    $summed[$field] = SupportedMinor::sum([$summed[$field], $amount[$field]]);
                }
                if (! in_array($after['quantity_units'], [0, InventoryIdentifiedCosts::ONE], true) || min($after) < 0
                    || $after['allowance_minor'] > $after['value_minor'] || ($after['quantity_units'] === 0 && $after['value_minor'] !== 0)) {
                    throw new DomainException('Individual stock and carrying value do not reconcile.');
                }
                $balances[$unitRef] = $after;
            }
            if ($summed['quantity_units'] !== $valuation['quantity_units'] || $summed['value_minor'] !== $valuation['value_minor']
                || $summed['allowance_minor'] !== ($valuation['allowance_minor'] ?? 0)) {
                throw new DomainException('The individual costs do not sum to the recorded stock valuation.');
            }
        }
        foreach ($units as $ref => $unit) {
            $balance = $balances[$ref];
            if (! isset($originEvents[$ref]) || $balance !== ['quantity_units' => $unit['remaining_units'], 'value_minor' => $unit['remaining_minor'],
                'allowance_minor' => $unit['remaining_allowance_minor']]
                || ($physical[$unit['product_id']][InventoryIdentifiedCosts::serialKey($unit['serial_number'])] ?? null) !== ($balance['quantity_units'] > 0)) {
                throw new DomainException('The current individual stock cost does not reconcile to its history.');
            }
        }

        return $assessmentBases;
    }
}

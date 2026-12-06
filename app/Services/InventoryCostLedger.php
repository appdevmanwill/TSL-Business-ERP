<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryOperation;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class InventoryCostLedger
{
    public function __construct(private InventoryIdentifiedCosts $identified) {}

    public function entries(int $companyId): Builder
    {
        return DB::table('inventory_valuations')->where('inventory_valuations.company_id', $companyId);
    }

    public function receive(InventoryAccountingPolicy $policy, int $productId, string $date, int $units, int $value, string $kind, ?int $operationId = null,
        int $allowance = 0, array $serials = [], array $returned = []): int
    {
        $id = $this->record($policy, $productId, $date, $kind, $units, $value, $operationId, $allowance);
        $method = $policy->methodFor($productId);
        if ($method === InventoryAccountingPolicy::SPECIFIC) {
            if ($kind === 'return') {
                $this->identified->record($policy->company_id, $id, $returned);
            } else {
                $this->identified->receipt($policy->company_id, $productId, $id, $units, $value, $serials);
            }
        } elseif ($method === 'fifo' && $units > 0) {
            DB::table('inventory_cost_lots')->insert(['inventory_valuation_id' => $id, 'product_id' => $productId,
                'remaining_units' => $units, 'remaining_minor' => $value, 'remaining_allowance_minor' => $allowance]);
        }

        return $id;
    }

    public function adjustAllowance(InventoryAccountingPolicy $policy, int $productId, string $date, int $adjustment, ?int $identifiedUnit = null): int
    {
        $id = $this->record($policy, $productId, $date, 'nrv_review', 0, 0, null, $adjustment);
        if ($identifiedUnit !== null) {
            $this->identified->record($policy->company_id, $id, [$identifiedUnit => [
                'quantity_units' => 0, 'value_minor' => 0, 'allowance_minor' => $adjustment,
            ]]);
        }

        return $id;
    }

    public function lots(int $companyId, int $productId): Builder
    {
        return DB::table('inventory_cost_lots as lots')->join('inventory_valuations as history', 'history.id', '=', 'lots.inventory_valuation_id')
            ->where('history.company_id', $companyId)->where('lots.product_id', $productId)->where('lots.remaining_units', '>', 0)
            ->orderBy('lots.id');
    }

    public static function carryingValue(object $row): int
    {
        return SupportedMinor::difference(SupportedMinor::amount($row->value_minor), SupportedMinor::amount($row->allowance_minor));
    }

    public function issue(InventoryAccountingPolicy $policy, int $productId, string $date, int $units, string $kind, int $operationId, ?int $sourceValuationId = null): int
    {
        $state = $this->valuationTotals($policy->company_id, $productId, lock: true);
        if ($units <= 0 || $units > $state['units']) {
            throw new DomainException('There are insufficient valued units for this stock issue.');
        }
        $allocations = [];
        $cost = 0;
        $allowance = 0;
        $method = $policy->methodFor($productId);
        if ($method === InventoryAccountingPolicy::SPECIFIC) {
            $movement = InventoryOperation::where('company_id', $policy->company_id)->where('product_id', $productId)->findOrFail($operationId);
            $amounts = $this->identified->issueBasis($movement, $sourceValuationId);
            $id = $this->record($policy, $productId, $date, $kind, -$units, SupportedMinor::sum(array_column($amounts, 'value_minor')),
                $operationId, SupportedMinor::sum(array_column($amounts, 'allowance_minor')));
            $this->identified->record($policy->company_id, $id, $amounts);

            return $id;
        }
        if ($method === 'weighted_average') {
            $cost = Money::proportion($state['value'], $units, $state['units']);
            $allowance = Money::proportion($state['allowance'], $units, $state['units']);
        } else {
            $remaining = $units;
            $held = app(BilledSupplierReturns::class)->heldLots($policy->company_id, $productId, $operationId);
            $lots = $this->lots($policy->company_id, $productId)
                ->when($sourceValuationId, fn ($query) => $query->where('lots.inventory_valuation_id', $sourceValuationId))
                ->lockForUpdate()->get(['lots.*']);
            foreach ($lots as $lot) {
                $take = min($remaining, (int) $lot->remaining_units - ($held[$lot->inventory_valuation_id] ?? 0));
                if ($take <= 0) {
                    continue;
                }
                $share = Money::proportion((int) $lot->remaining_minor, $take, (int) $lot->remaining_units);
                $allowanceShare = Money::proportion((int) $lot->remaining_allowance_minor, $take, (int) $lot->remaining_units);
                DB::table('inventory_cost_lots')->where('id', $lot->id)->update([
                    'remaining_units' => $lot->remaining_units - $take, 'remaining_minor' => $lot->remaining_minor - $share,
                    'remaining_allowance_minor' => $lot->remaining_allowance_minor - $allowanceShare,
                ]);
                $allocations[] = ['valuation_id' => (int) $lot->inventory_valuation_id, 'quantity_units' => $take, 'cost_minor' => $share]
                    + ($allowanceShare ? ['allowance_minor' => $allowanceShare] : []);
                $cost = SupportedMinor::sum([$cost, $share]);
                $allowance = SupportedMinor::sum([$allowance, $allowanceShare]);
                $remaining -= $take;
                if ($remaining === 0) {
                    break;
                }
            }
            if ($remaining !== 0) {
                throw new DomainException($sourceValuationId ? 'The original FIFO receipt lot has insufficient units for this return.'
                    : 'FIFO lot quantities do not reconcile to the valuation ledger.');
            }
            if ($cost > $state['value'] || ($units === $state['units'] && $cost !== $state['value'])) {
                throw new DomainException('FIFO lot values do not reconcile to the valuation ledger.');
            }
        }

        return $this->record($policy, $productId, $date, $kind, -$units, -$cost, $operationId, -$allowance, $allocations);
    }

    public function totals(int $companyId, int $productId, bool $lock = false): array
    {
        $state = $this->valuationTotals($companyId, $productId, $lock);

        return ['units' => $state['units'], 'value' => $state['value']];
    }

    public function valuationTotals(int $companyId, int $productId, bool $lock = false): array
    {
        $state = $this->entries($companyId)->where('product_id', $productId)
            ->selectRaw('COALESCE(SUM(quantity_units), 0) AS units, COALESCE(SUM(value_minor), 0) AS value, COALESCE(SUM(allowance_minor), 0) AS allowance')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return ['units' => SupportedMinor::amount($state->units), 'value' => SupportedMinor::amount($state->value), 'allowance' => SupportedMinor::amount($state->allowance)];
    }

    private function record(InventoryAccountingPolicy $policy, int $productId, string $date, string $kind, int $units, int $value, ?int $operationId, int $allowance, array $allocations = []): int
    {
        $state = $this->valuationTotals($policy->company_id, $productId, lock: true);
        $newUnits = SupportedMinor::sum([$state['units'], $units]);
        $newValue = SupportedMinor::sum([$state['value'], $value]);
        $newAllowance = SupportedMinor::sum([$state['allowance'], $allowance]);
        if ($newUnits < 0 || $newValue < 0 || ($newUnits === 0 && $newValue !== 0) || $newAllowance < 0 || $newAllowance > $newValue) {
            throw new DomainException('The stock quantity and carrying value do not reconcile.');
        }

        return DB::table('inventory_valuations')->insertGetId(['company_id' => $policy->company_id, 'product_id' => $productId,
            'inventory_operation_id' => $operationId, 'entry_date' => $date, 'kind' => $kind, 'quantity_units' => $units,
            'value_minor' => $value, 'allowance_minor' => $allowance, 'allocations' => $allocations ? json_encode($allocations, JSON_THROW_ON_ERROR) : null,
            'created_at' => now(), 'updated_at' => now()]);
    }
}

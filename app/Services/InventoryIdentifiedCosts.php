<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\InventoryOperation;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class InventoryIdentifiedCosts
{
    public const ONE = 10000;

    public static function serialKey(string $serial): string
    {
        return hash('sha256', mb_strtolower(trim($serial)));
    }

    public function units(int $companyId, int $productId): Builder
    {
        return DB::table('inventory_identified_units')->where('company_id', $companyId)->where('product_id', $productId);
    }

    public function receipt(int $companyId, int $productId, int $valuationId, int $quantity, int $value, array $serials): void
    {
        $names = array_map(trim(...), $serials);
        $keys = array_map(self::serialKey(...), $names);
        if ($names === [] || in_array('', $names, true) || count($names) * self::ONE !== $quantity
            || count(array_unique($keys)) !== count($keys)
            || $this->units($companyId, $productId)->whereIn('serial_key', $keys)->exists()) {
            throw new DomainException('Book a cost for each distinct original serial in the receipt or approved opening count.');
        }
        $units = [];
        $prior = 0;
        $now = now();
        foreach ($names as $index => $name) {
            $amount = Money::proportion($value, $index + 1, count($names));
            $id = DB::table('inventory_identified_units')->insertGetId([
                'company_id' => $companyId, 'product_id' => $productId, 'origin_valuation_id' => $valuationId,
                'serial_number' => $name, 'serial_key' => $keys[$index], 'remaining_units' => 0, 'remaining_minor' => 0,
                'remaining_allowance_minor' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $units[$id] = ['quantity_units' => self::ONE, 'value_minor' => $amount - $prior, 'allowance_minor' => 0];
            $prior = $amount;
        }
        $this->record($companyId, $valuationId, $units);
    }

    public function issueBasis(InventoryOperation $movement, ?int $originValuationId = null): array
    {
        $units = $this->units($movement->company_id, $movement->product_id)->where('remaining_units', self::ONE)
            ->when($originValuationId !== null, fn ($query) => $query->where('origin_valuation_id', $originValuationId))
            ->whereIn('serial_key', $this->movementSerials($movement))->orderBy('id')->lockForUpdate()->get();
        if ($units->count() * self::ONE !== $movement->quantity_units) {
            throw new DomainException('The selected serials must have available individual costs from the required stock source.');
        }

        return $units->mapWithKeys(fn ($unit) => [$unit->id => [
            'quantity_units' => -self::ONE, 'value_minor' => -SupportedMinor::amount($unit->remaining_minor),
            'allowance_minor' => -SupportedMinor::amount($unit->remaining_allowance_minor),
        ]])->all();
    }

    public function returnBasis(InventoryOperation $movement, int $issueValuationId): array
    {
        $units = $this->units($movement->company_id, $movement->product_id)->where('remaining_units', 0)
            ->whereIn('serial_key', $this->movementSerials($movement))->orderBy('id')->lockForUpdate()->pluck('id');
        $issued = DB::table('inventory_identified_amounts')->where('company_id', $movement->company_id)
            ->where('inventory_valuation_id', $issueValuationId)->whereIn('inventory_identified_unit_id', $units)
            ->where('quantity_units', -self::ONE)->orderBy('id')->lockForUpdate()->get();
        if ($issued->count() * self::ONE !== $movement->quantity_units) {
            throw new DomainException('Return serials with a recorded individual cost on the original dispatch.');
        }

        return $issued->mapWithKeys(fn ($amount) => [$amount->inventory_identified_unit_id => [
            'quantity_units' => self::ONE, 'value_minor' => -SupportedMinor::amount($amount->value_minor),
            'allowance_minor' => -SupportedMinor::amount($amount->allowance_minor),
        ]])->all();
    }

    public function record(int $companyId, int $valuationId, array $amounts): void
    {
        $now = now();
        foreach ($amounts as $unitId => $amount) {
            $query = DB::table('inventory_identified_units')->where('company_id', $companyId)->where('id', $unitId);
            $unit = (clone $query)->lockForUpdate()->first();
            if (! $unit) {
                throw new DomainException('The individually valued stock unit is unavailable.');
            }
            $remainingUnits = SupportedMinor::sum([$unit->remaining_units, $amount['quantity_units']]);
            $cost = SupportedMinor::sum([$unit->remaining_minor, $amount['value_minor']]);
            $allowance = SupportedMinor::sum([$unit->remaining_allowance_minor, $amount['allowance_minor']]);
            if (! in_array($remainingUnits, [0, self::ONE], true) || $cost < 0 || $allowance < 0 || $allowance > $cost
                || ($remainingUnits === 0 && $cost !== 0)) {
                throw new DomainException('The stock unit cost no longer reconciles to the recorded movement.');
            }
            $query->update(['remaining_units' => $remainingUnits, 'remaining_minor' => $cost, 'remaining_allowance_minor' => $allowance, 'updated_at' => $now]);
            DB::table('inventory_identified_amounts')->insert($amount + [
                'company_id' => $companyId, 'inventory_valuation_id' => $valuationId, 'inventory_identified_unit_id' => $unitId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function movementSerials(InventoryOperation $movement): array
    {
        return array_map(self::serialKey(...), array_column($movement->serial_entries, 'serial_number'));
    }
}

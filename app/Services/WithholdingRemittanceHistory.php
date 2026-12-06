<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WithholdingRemittanceHistory
{
    public function active(int $company, string $date): Builder
    {
        $returned = $this->returnedItems($company)->where('reversal.returned_on', '<=', $date)->groupBy('line.id')
            ->selectRaw('line.id, SUM(COALESCE(allocation.amount_minor, line.amount_minor, deduction.amount_minor)) AS amount_minor,
                SUM(COALESCE(allocation.base_amount_minor, line.base_amount_minor, deduction.base_amount_minor)) AS base_amount_minor');
        $balance = $this->items($company)->where('receipt.remittance_date', '<=', $date)
            ->leftJoinSub($returned, 'returned', 'returned.id', '=', 'line.id')
            ->whereRaw('COALESCE(line.amount_minor, deduction.amount_minor) > COALESCE(returned.amount_minor, 0)')
            ->groupBy('line.deduction_id')
            ->selectRaw('line.deduction_id, MAX(receipt.id) AS receipt_id,
                COUNT(receipt.id) AS receipt_count,
                SUM(COALESCE(line.amount_minor, deduction.amount_minor) - COALESCE(returned.amount_minor, 0)) AS amount_minor,
                SUM(COALESCE(line.base_amount_minor, deduction.base_amount_minor) - COALESCE(returned.base_amount_minor, 0)) AS base_amount_minor');

        return DB::query()->fromSub($balance, 'balance')->join('withholding_remittances as last_receipt', 'last_receipt.id', '=', 'balance.receipt_id')
            ->select(['balance.deduction_id', 'balance.amount_minor', 'balance.base_amount_minor', 'balance.receipt_count', 'last_receipt.id',
                'last_receipt.remittance_date', 'last_receipt.evidence_reference']);
    }

    public function items(int $company): Builder
    {
        return DB::table('withholding_remittance_items as line')
            ->join('withholding_remittances as receipt', 'receipt.id', '=', 'line.remittance_id')
            ->join('withholding_entries as deduction', 'deduction.id', '=', 'line.deduction_id')
            ->where('receipt.company_id', $company)->where('deduction.company_id', $company);
    }

    public function returnedItems(int $company): Builder
    {
        return $this->items($company)->join('withholding_remittance_returns as reversal', 'reversal.remittance_id', '=', 'receipt.id')
            ->leftJoin('withholding_remittance_return_items as allocation', fn ($join) => $join->on('allocation.return_id', '=', 'reversal.id')
                ->on('allocation.remittance_item_id', '=', 'line.id'))
            ->where('reversal.company_id', $company)->where('reversal.status', 'approved')
            ->where(fn ($query) => $query->whereNull('reversal.deduction_minor')->orWhereNotNull('allocation.id'));
    }

    public function returns(int $company, string $start, string $through): Builder
    {
        return DB::table('withholding_remittance_returns as reversal')
            ->join('withholding_remittances as receipt', 'receipt.id', '=', 'reversal.remittance_id')
            ->where('reversal.company_id', $company)->where('receipt.company_id', $company)
            ->where('reversal.status', 'approved')->whereBetween('reversal.returned_on', [$start, $through]);
    }

    public function usedForPosting(int $company, array $deductions, string $date): array
    {
        $items = $this->items($company)->whereIn('line.deduction_id', $deductions)
            ->selectRaw('line.id, line.deduction_id, receipt.remittance_date,
                COALESCE(line.amount_minor, deduction.amount_minor) AS amount_minor,
                COALESCE(line.base_amount_minor, deduction.base_amount_minor) AS base_amount_minor')->lockForUpdate()->get();
        $returns = $this->returnedItems($company)->whereIn('line.deduction_id', $deductions)
            ->selectRaw('line.id, reversal.returned_on, COALESCE(allocation.amount_minor, line.amount_minor, deduction.amount_minor) AS amount_minor,
                COALESCE(allocation.base_amount_minor, line.base_amount_minor, deduction.base_amount_minor) AS base_amount_minor')->lockForUpdate()->get();
        if ($items->contains(fn ($row) => $row->remittance_date > $date) || $returns->contains(fn ($row) => $row->returned_on > $date)) {
            throw new DomainException('A replacement remittance cannot precede existing remittances or cash returns on the deduction.');
        }
        $byItem = $returns->groupBy('id');

        return $items->groupBy('deduction_id')->map(function ($rows) use ($byItem) {
            $remaining = $rows->map(function ($row) use ($byItem) {
                $returned = $byItem->get($row->id, collect());

                return ['amount_minor' => SupportedMinor::difference($row->amount_minor, SupportedMinor::sum($returned->pluck('amount_minor'))),
                    'base_amount_minor' => SupportedMinor::difference($row->base_amount_minor, SupportedMinor::sum($returned->pluck('base_amount_minor')))];
            });

            return ['amount_minor' => SupportedMinor::sum($remaining->pluck('amount_minor')),
                'base_amount_minor' => SupportedMinor::sum($remaining->pluck('base_amount_minor'))];
        })->all();
    }
}

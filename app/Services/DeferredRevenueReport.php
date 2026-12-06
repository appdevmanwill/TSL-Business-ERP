<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DeferredRevenueReport
{
    public function __construct(private ContractAccounting $accounting) {}

    public function through(int $company, CarbonImmutable $through): ?array
    {
        $policy = $this->accounting->policy($company);
        if (! $policy) {
            return null;
        }
        $asOf = $through->toDateString();
        $start = $through->startOfMonth()->subMonthsNoOverflow(11);
        $from = $start->toDateString();
        $contractMovements = DB::table('contract_movements as movement')
            ->join('service_contracts as contract', 'contract.id', '=', 'movement.service_contract_id')
            ->where('contract.company_id', $company)->where('contract.policy_id', $policy->id)
            ->where('movement.status', 'posted')->where('movement.posting_on', '<=', $asOf);
        $verified = (clone $contractMovements)->join('journal_entries as journal', function ($join) use ($company) {
            $join->on('journal.id', '=', 'movement.journal_entry_id')->on('journal.entry_date', '=', 'movement.posting_on')
                ->where('journal.company_id', $company)->where('journal.status', 'posted')
                ->where(fn ($source) => $source
                    ->where(fn ($match) => $match->where('movement.kind', 'recognition')->where('journal.source_type', ContractAccounting::RECOGNITION)
                        ->whereColumn('journal.source_id', 'movement.id'))
                    ->orWhere(fn ($match) => $match->whereIn('movement.kind', ['invoice', 'credit'])->where('journal.source_type', 'business_document')
                        ->whereColumn('journal.source_id', 'movement.business_document_id'))
                    ->orWhere(fn ($match) => $match->where('movement.kind', 'advance')->where('journal.source_type', ContractAdvances::SOURCE)
                        ->whereColumn('journal.source_id', 'movement.advance_review_id')));
        });
        $unverified = $contractMovements->count() - (clone $verified)->count();
        $bucket = "CASE WHEN journal.entry_date < ? THEN 'opening' ELSE SUBSTR(journal.entry_date, 1, 7) END";
        $movements = (clone $verified)->selectRaw("{$bucket} AS period", [$from])->groupBy('period')
            ->selectRaw("SUM(CASE WHEN movement.kind = 'invoice' THEN movement.amount_minor ELSE 0 END) AS invoiced_minor,
                SUM(CASE WHEN movement.kind = 'credit' THEN -movement.amount_minor ELSE 0 END) AS credits_minor,
                SUM(CASE WHEN movement.kind = 'recognition' THEN movement.amount_minor ELSE 0 END) AS earned_minor,
                SUM(CASE WHEN movement.kind IN ('invoice', 'credit') THEN movement.liability_delta_minor ELSE 0 END) AS billing_effect_minor,
                SUM(CASE WHEN movement.kind = 'recognition' THEN movement.liability_delta_minor ELSE 0 END) AS recognition_effect_minor,
                SUM(CASE WHEN movement.kind = 'advance' THEN movement.liability_delta_minor ELSE 0 END) AS advance_effect_minor,
                SUM(movement.asset_delta_minor) AS asset_effect_minor")->get()->keyBy('period');
        $ledger = DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
            ->where('journal.company_id', $company)->where('journal.status', 'posted')->where('journal.entry_date', '<=', $asOf)
            ->whereIn('line.account_id', [$policy->asset_account_id, $policy->liability_account_id])
            ->selectRaw("{$bucket} AS period", [$from])->groupBy('period')
            ->selectRaw('SUM(CASE WHEN line.account_id = ? THEN line.debit_minor - line.credit_minor ELSE 0 END) AS asset_minor,
                SUM(CASE WHEN line.account_id = ? THEN line.credit_minor - line.debit_minor ELSE 0 END) AS deferred_minor',
                [$policy->asset_account_id, $policy->liability_account_id])->get()->keyBy('period');

        $first = $this->amounts($movements['opening'] ?? null);
        $asset = $first['asset_effect_minor'];
        $deferred = SupportedMinor::sum([$first['billing_effect_minor'], $first['recognition_effect_minor'], $first['advance_effect_minor']]);
        $glAsset = SupportedMinor::amount($ledger['opening']->asset_minor ?? 0);
        $glDeferred = SupportedMinor::amount($ledger['opening']->deferred_minor ?? 0);
        $reconciles = $asset === $glAsset && $deferred === $glDeferred && $unverified === 0;
        $rows = [];
        for ($date = $start; $date <= $through; $date = $date->addMonthNoOverflow()) {
            $period = $date->format('Y-m');
            $posted = $this->amounts($movements[$period] ?? null);
            $opening = $deferred;
            $deferred = SupportedMinor::sum([$deferred, $posted['billing_effect_minor'], $posted['recognition_effect_minor'], $posted['advance_effect_minor']]);
            $asset = SupportedMinor::sum([$asset, $posted['asset_effect_minor']]);
            $glDeferred = SupportedMinor::sum([$glDeferred, $ledger[$period]->deferred_minor ?? 0]);
            $glAsset = SupportedMinor::sum([$glAsset, $ledger[$period]->asset_minor ?? 0]);
            $reconciles = $reconciles && $deferred === $glDeferred && $asset === $glAsset;
            $rows[] = $posted + [
                'period' => $period, 'opening_minor' => $opening, 'closing_minor' => $deferred,
                'deferred_difference_minor' => SupportedMinor::difference($deferred, $glDeferred),
                'asset_difference_minor' => SupportedMinor::difference($asset, $glAsset),
            ];
        }

        return ['from' => $from, 'months' => $rows, 'contracts' => $this->contracts($company, $verified),
            'deferred_minor' => $deferred, 'asset_minor' => $asset, 'deferred_ledger_minor' => $glDeferred,
            'asset_ledger_minor' => $glAsset, 'unverified_movements' => $unverified, 'reconciles' => $reconciles];
    }

    private function amounts(?object $row): array
    {
        $result = [];
        foreach (['invoiced_minor', 'credits_minor', 'earned_minor', 'billing_effect_minor', 'recognition_effect_minor', 'advance_effect_minor', 'asset_effect_minor'] as $field) {
            $result[$field] = SupportedMinor::amount($row->$field ?? 0);
        }

        return $result;
    }

    private function contracts(int $company, Builder $verified): array
    {
        return $verified->leftJoin('contacts as customer', fn ($join) => $join->on('customer.id', '=', 'contract.customer_id')->where('customer.company_id', $company))
            ->groupBy('contract.id', 'contract.reference', 'contract.price_minor', 'customer.name')
            ->select('contract.id', 'contract.reference', 'contract.price_minor', 'customer.name as customer')
            ->selectRaw("SUM(CASE WHEN movement.kind = 'recognition' THEN movement.amount_minor ELSE 0 END) AS earned_minor,
                SUM(CASE WHEN movement.kind IN ('invoice', 'credit') THEN movement.amount_minor ELSE 0 END) AS billed_minor,
                SUM(CASE WHEN movement.kind = 'advance' THEN movement.amount_minor ELSE 0 END) AS advance_minor,
                SUM(movement.liability_delta_minor) AS deferred_minor, SUM(movement.asset_delta_minor) AS asset_minor")
            ->orderByDesc('deferred_minor')->orderBy('contract.id')->get()->map(function ($row) {
                $row->remaining_minor = SupportedMinor::difference($row->price_minor, $row->earned_minor);
                foreach (['billed_minor', 'earned_minor', 'advance_minor', 'deferred_minor', 'asset_minor'] as $field) {
                    $row->$field = SupportedMinor::amount($row->$field);
                }
                unset($row->price_minor);

                return $row;
            })->all();
    }
}

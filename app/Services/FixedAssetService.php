<?php

namespace App\Services;

use App\Models\Account;
use App\Models\FixedAsset;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class FixedAssetService
{
    public function __construct(private JournalService $journals) {}

    public function depreciate(FixedAsset $asset, string $date, ?int $userId = null): int
    {
        return DB::transaction(function () use ($asset, $date, $userId) {
            $asset = FixedAsset::lockForUpdate()->findOrFail($asset->id);
            if ($asset->acquisition_mode === 'opening_register' && ! $asset->acquisition_line_id) {
                throw new DomainException('Link the recorded capitalisation before posting depreciation for this opening-register asset.');
            }
            if (! in_array($asset->status, ['active', 'archived'], true) || $asset->acquired_on->toDateString() > $date) {
                throw new DomainException('Asset must be active and acquired before depreciation.');
            }
            if ($asset->method !== 'straight_line' || $asset->useful_life_months < 1 || $asset->residual_value_minor < 0 || $asset->residual_value_minor > $asset->cost_minor) {
                throw new DomainException('Invalid straight-line depreciation policy.');
            }
            $expense = Account::where('company_id', $asset->company_id)->where('active', true)->findOrFail($asset->depr_expense_account_id);
            $contra = Account::where('company_id', $asset->company_id)->where('active', true)->findOrFail($asset->accum_depr_account_id);
            if ($expense->type !== 'expense' || $contra->type !== 'asset' || $contra->normal_balance !== 'credit' || $contra->subtype !== 'accumulated_depreciation' || $expense->id === $contra->id) {
                throw new DomainException('Depreciation requires an expense account and a distinct accumulated-depreciation contra-asset.');
            }
            $depreciable = $asset->cost_minor - $asset->residual_value_minor;
            // Full-month straight line with catch-up: acquisition month is month one.
            // Elapsed months advance even when a rounded monthly amount is zero.
            $postingMonth = CarbonImmutable::parse($date)->startOfMonth();
            $acquisitionMonth = CarbonImmutable::parse($asset->acquired_on)->startOfMonth();
            $elapsed = (int) $acquisitionMonth->diffInMonths($postingMonth) + 1;
            $next = min($asset->useful_life_months, $elapsed);
            $target = Money::proportion($depreciable, $next, $asset->useful_life_months);
            $amount = min(max(0, $target - $asset->accumulated_depreciation_minor), max(0, $depreciable - $asset->accumulated_depreciation_minor));
            if ($amount === 0) {
                return 0;
            }
            $sourceId = $asset->id * 1000000 + (int) date('Ym', strtotime($date));
            $this->journals->post($asset->company_id, $date, 'Depreciation: '.$asset->name, [
                ['account_id' => $asset->depr_expense_account_id, 'debit_minor' => $amount, 'credit_minor' => 0],
                ['account_id' => $asset->accum_depr_account_id, 'debit_minor' => 0, 'credit_minor' => $amount],
            ], 'fixed_asset_depreciation', $sourceId, $userId);
            $asset->increment('accumulated_depreciation_minor', $amount);

            return $amount;
        });
    }
}

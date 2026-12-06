<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AssetPolicy;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AssetRegisterService
{
    public function policy(Company $company, User $actor, array $input): AssetPolicy
    {
        abort_unless($actor->hasPermission($company->id, 'assets.manage'), 403);
        $data = validator($input, ['code' => 'required|regex:/\A[A-Z0-9_-]{2,40}\z/D', 'name' => 'required|string|max:150', 'effective_from' => 'required|date_format:Y-m-d', 'useful_life_months' => 'required|integer|min:1|max:1200', 'tax_class' => 'nullable|integer|between:1,3', 'confirmed' => 'required|accepted'])->validate();

        return DB::transaction(function () use ($company, $actor, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $version = 1 + (int) AssetPolicy::where('company_id', $company->id)->where('code', $data['code'])->max('version');
            unset($data['confirmed']);
            $policy = AssetPolicy::create($data + ['company_id' => $company->id, 'version' => $version, 'method' => 'straight_line', 'active' => true]);
            app(AuditService::class)->record('asset.policy_version_created', $policy, [], ['code' => $policy->code, 'version' => $version], [], $company->id, $actor->id);

            return $policy;
        });
    }

    public function create(Company $company, User $actor, array $input): FixedAsset
    {
        abort_unless($actor->hasPermission($company->id, 'assets.manage'), 403);
        $input += ['mode' => 'opening_register', 'currency' => $company->base_currency, 'exchange_rate' => '1'];
        $d = validator($input, ['name' => 'required|string|max:255', 'category' => 'required|string|max:100', 'serial_number' => 'nullable|string|max:100', 'location' => 'nullable|string|max:150', 'custodian' => 'nullable|string|max:150', 'asset_account_id' => 'required|integer', 'accum_depr_account_id' => 'required|integer', 'depr_expense_account_id' => 'required|integer', 'acquired_on' => 'required|date_format:Y-m-d', 'cost' => 'required|numeric|min:.01', 'residual_value' => 'nullable|numeric|min:0|lte:cost', 'useful_life_months' => 'required|integer|min:1|max:1200', 'policy_id' => 'nullable|integer', 'currency' => ['required', Rule::in(DocumentSettingsService::CURRENCIES)], 'exchange_rate' => 'required|numeric|min:0.00000001', 'mode' => 'required|in:opening_register,cash_purchase,existing_journal', 'cash_account_id' => 'nullable|integer', 'acquisition_line_id' => 'nullable|integer', 'confirmed' => 'required|accepted', 'reference' => 'required|string|min:5|max:255'])->validate();

        return DB::transaction(function () use ($company, $actor, $d) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            Money::assertCurrencyRate($company->base_currency, $d['currency'], $d['exchange_rate']);
            $assetAccount = Account::where('company_id', $company->id)->where('active', true)->findOrFail($d['asset_account_id']);
            $contra = Account::where('company_id', $company->id)->where('active', true)->findOrFail($d['accum_depr_account_id']);
            $expense = Account::where('company_id', $company->id)->where('active', true)->findOrFail($d['depr_expense_account_id']);
            if ($assetAccount->type !== 'asset' || $assetAccount->subtype !== 'fixed_asset' || $contra->type !== 'asset' || $contra->subtype !== 'accumulated_depreciation' || $contra->normal_balance !== 'credit' || $expense->type !== 'expense') {
                throw new DomainException('Choose fixed-asset, accumulated-depreciation and depreciation-expense account mappings.');
            }
            $native = Money::fromDecimal($d['cost']);
            $residual = Money::fromDecimal($d['residual_value'] ?? '0');
            $cost = Money::baseAmount($native, $d['exchange_rate']);
            if ($cost <= 0) {
                throw new DomainException('Functional-currency acquisition cost must be positive.');
            }
            $policy = null;
            if (! empty($d['policy_id'])) {
                $policy = AssetPolicy::where('company_id', $company->id)->where('active', true)->whereDate('effective_from', '<=', $d['acquired_on'])->findOrFail($d['policy_id']);
                if ($policy->useful_life_months !== (int) $d['useful_life_months']) {
                    throw new DomainException('The selected class policy life must match this acquisition snapshot. Choose a new policy version for a different life.');
                }
            }
            $line = null;
            if ($d['mode'] === 'existing_journal') {
                $line = JournalLine::join('journal_entries as j', 'j.id', '=', 'journal_lines.journal_entry_id')->where('j.company_id', $company->id)->where('j.status', 'posted')->where('journal_lines.account_id', $assetAccount->id)->where('journal_lines.debit_minor', $cost)->where('journal_lines.credit_minor', 0)->whereDate('j.entry_date', '<=', $d['acquired_on'])->select('journal_lines.*')->findOrFail($d['acquisition_line_id'] ?? 0);
                if (FixedAsset::where('acquisition_line_id', $line->id)->exists()) {
                    throw new DomainException('This capitalised journal line already belongs to an asset. Do not capitalise it twice.');
                }
            }
            $asset = FixedAsset::create(['company_id' => $company->id, 'name' => $d['name'], 'category' => $d['category'], 'serial_number' => $d['serial_number'] ?? null, 'location' => $d['location'] ?? null, 'custodian' => $d['custodian'] ?? null, 'asset_account_id' => $assetAccount->id, 'accum_depr_account_id' => $contra->id, 'depr_expense_account_id' => $expense->id, 'acquired_on' => $d['acquired_on'], 'cost_minor' => $cost, 'residual_value_minor' => Money::baseAmount($residual, $d['exchange_rate']), 'currency' => $d['currency'], 'exchange_rate' => $d['exchange_rate'], 'native_cost_minor' => $native, 'native_residual_minor' => $residual, 'useful_life_months' => $d['useful_life_months'], 'method' => 'straight_line', 'status' => 'active', 'acquisition_mode' => $d['mode'], 'acquisition_line_id' => $line?->id, 'policy_snapshot' => $policy?->only(['code', 'name', 'version', 'effective_from', 'useful_life_months', 'method', 'tax_class']) ?? ['method' => 'straight_line', 'useful_life_months' => $d['useful_life_months'], 'source' => 'reviewed asset-specific policy']]);
            if ($d['mode'] === 'cash_purchase') {
                abort_unless($actor->hasPermission($company->id, 'assets.post'), 403);
                $cash = Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])->findOrFail($d['cash_account_id'] ?? 0);
                $journal = app(JournalService::class)->post($company->id, $d['acquired_on'], 'Acquire '.$asset->name, [['account_id' => $assetAccount->id, 'debit_minor' => $cost, 'credit_minor' => 0], ['account_id' => $cash->id, 'debit_minor' => 0, 'credit_minor' => $cost]], 'fixed_asset_acquisition', $asset->id, $actor->id, ['reference' => $d['reference'], 'currency' => $d['currency'], 'exchange_rate' => $d['exchange_rate'], 'native_cost_minor' => $native]);
                $asset->update(['acquisition_line_id' => $journal->lines()->where('account_id', $assetAccount->id)->value('id')]);
            }
            app(AuditService::class)->record('asset.acquired', $asset, [], ['mode' => $d['mode'], 'reference' => $d['reference'], 'cost_minor' => $cost, 'currency' => $d['currency']], [], $company->id, $actor->id);

            return $asset;
        });
    }

    public function dispose(FixedAsset $asset, User $actor, array $input): void
    {
        abort_unless($actor->hasPermission($asset->company_id, 'assets.post'), 403);
        $d = validator($input, ['date' => 'required|date_format:Y-m-d', 'proceeds' => 'required|numeric|min:0', 'cash_account_id' => 'nullable|integer', 'gain_account_id' => 'required|integer', 'loss_account_id' => 'required|integer', 'reason' => 'required|string|min:8|max:500', 'confirmed' => 'required|accepted'])->validate();
        DB::transaction(function () use ($asset, $actor, $d) {
            $asset = FixedAsset::lockForUpdate()->findOrFail($asset->id);
            $company = Company::findOrFail($asset->company_id);
            if (! in_array($asset->status, ['active', 'archived'], true) || $d['date'] < $asset->acquired_on->toDateString() || $d['date'] > $company->localNow()->toDateString()) {
                throw new DomainException('Choose an active/archived asset and a valid disposal date.');
            }
            $later = JournalEntry::where('company_id', $company->id)->where('source_type', 'fixed_asset_depreciation')->whereDate('entry_date', '>', $d['date'])->whereBetween('source_id', [$asset->id * 1000000, ($asset->id + 1) * 1000000 - 1])->exists();
            if ($later) {
                throw new DomainException('Disposal cannot precede posted depreciation.');
            }
            if (! $asset->acquisition_line_id) {
                throw new DomainException('Link this legacy/opening asset to its recorded capitalisation line before disposal. No new acquisition is posted by linking.');
            }
            $gain = Account::where('company_id', $company->id)->where('active', true)->whereIn('type', ['income', 'other_income'])->findOrFail($d['gain_account_id']);
            $loss = Account::where('company_id', $company->id)->where('active', true)->where('type', 'expense')->findOrFail($d['loss_account_id']);
            $proceeds = Money::fromDecimal($d['proceeds']);
            $nbv = $asset->cost_minor - $asset->accumulated_depreciation_minor;
            $difference = $proceeds - $nbv;
            $lines = [['account_id' => $asset->asset_account_id, 'debit_minor' => 0, 'credit_minor' => $asset->cost_minor]];
            if ($asset->accumulated_depreciation_minor > 0) {
                $lines[] = ['account_id' => $asset->accum_depr_account_id, 'debit_minor' => $asset->accumulated_depreciation_minor, 'credit_minor' => 0];
            }
            if ($proceeds > 0) {
                $cash = Account::where('company_id', $company->id)->where('active', true)->whereIn('subtype', ['cash', 'bank'])->findOrFail($d['cash_account_id'] ?? 0);
                $lines[] = ['account_id' => $cash->id, 'debit_minor' => $proceeds, 'credit_minor' => 0];
            }
            if ($difference !== 0) {
                $lines[] = ['account_id' => $difference > 0 ? $gain->id : $loss->id, 'debit_minor' => max(0, -$difference), 'credit_minor' => max(0, $difference)];
            }
            app(JournalService::class)->post($company->id, $d['date'], 'Dispose '.$asset->name, $lines, 'fixed_asset_disposal', $asset->id, $actor->id, ['reason' => $d['reason'], 'carrying_minor' => $nbv, 'proceeds_minor' => $proceeds]);
            $asset->update(['status' => $proceeds > 0 ? 'disposed' : 'retired', 'disposed_on' => $d['date'], 'disposal_proceeds_minor' => $proceeds]);
            app(AuditService::class)->record('asset.disposed', $asset, [], ['reason' => $d['reason'], 'date' => $d['date'], 'proceeds_minor' => $proceeds], [], $company->id, $actor->id);
        });
    }

    public function link(FixedAsset $asset, User $actor, int $lineId): void
    {
        abort_unless($actor->hasPermission($asset->company_id, 'assets.manage') && $actor->hasPermission($asset->company_id, 'accounting.view'), 403);
        DB::transaction(function () use ($asset, $actor, $lineId) {
            Company::whereKey($asset->company_id)->lockForUpdate()->firstOrFail();
            $asset = FixedAsset::lockForUpdate()->findOrFail($asset->id);
            if ($asset->acquisition_line_id) {
                throw new DomainException('The acquisition source is already linked and cannot be replaced.');
            }$line = JournalLine::join('journal_entries as j', 'j.id', '=', 'journal_lines.journal_entry_id')->where('j.company_id', $asset->company_id)->where('j.status', 'posted')->where('journal_lines.account_id', $asset->asset_account_id)->where('journal_lines.debit_minor', $asset->cost_minor)->where('journal_lines.credit_minor', 0)->whereDate('j.entry_date', '<=', $asset->acquired_on)->select('journal_lines.*')->findOrFail($lineId);
            if (FixedAsset::where('acquisition_line_id', $lineId)->exists()) {
                throw new DomainException('This acquisition line is already assigned.');
            }$asset->update(['acquisition_line_id' => $lineId, 'acquisition_mode' => 'existing_journal']);
            app(AuditService::class)->record('asset.acquisition_linked', $asset, [], ['line_id' => $lineId], [], $asset->company_id, $actor->id);
        });
    }

    public function archive(FixedAsset $asset, User $actor): void
    {
        abort_unless($actor->hasPermission($asset->company_id, 'assets.manage'), 403);
        DB::transaction(function () use ($asset, $actor) {
            $asset = FixedAsset::lockForUpdate()->findOrFail($asset->id);
            if (! in_array($asset->status, ['active', 'archived'], true)) {
                throw new DomainException('Disposed/retired asset history cannot be reactivated.');
            }$asset->update(['status' => $asset->status === 'active' ? 'archived' : 'active', 'archived_at' => $asset->status === 'active' ? now() : null]);
            app(AuditService::class)->record('asset.archive_changed', $asset, [], ['status' => $asset->status], [], $asset->company_id, $actor->id);
        });
    }
}

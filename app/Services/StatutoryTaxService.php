<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\TaxReturn;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Transparent, reproducible report computation. This service never calls JournalService. */
class StatutoryTaxService
{
    public function policies(): array
    {
        return config('statutory.policies', []);
    }

    public function calculate(Company $company, array $input): array
    {
        $company = Company::findOrFail($company->id);
        $d = $this->validatedInput($input);
        $policy = $this->policies()[$d['policy_version']];
        $from = CarbonImmutable::parse($d['period_start']);
        $to = CarbonImmutable::parse($d['period_end']);
        $days = (int) $from->diffInDays($to) + 1;
        if ($company->country_code !== 'NG' || $d['period_start'] < $policy['effective_from'] || ($policy['effective_to'] && $d['period_end'] > $policy['effective_to']) || $days > 366) {
            throw new DomainException('Choose an applicable verified Nigerian policy and a basis period wholly within its effective dates, no longer than one year. Cross-regime periods need a verified transition policy.');
        }
        $income = app(FinancialStatementService::class)->incomeStatement($company->id, $d['period_start'], $d['period_end']);
        $softwareAmortisation = SupportedMinor::sum(array_column(array_filter($income['exp'],
            fn ($line) => $line['subtype'] === 'software_amortisation'), 'balance_minor'));
        $softwareImpairment = SupportedMinor::sum(array_column(array_filter($income['exp'],
            fn ($line) => $line['subtype'] === 'software_impairment'), 'balance_minor'));
        $softwareDisposal = DB::table('journal_entries')->where('company_id', $company->id)->where('status', 'posted')
            ->where('source_type', SoftwareAssetLifecycle::DISPOSAL)->whereBetween('entry_date', [$d['period_start'], $d['period_end']])->exists();
        if (($softwareAmortisation !== 0 || $softwareImpairment !== 0 || $softwareDisposal) && ! isset($d['software_treatment_reference'])) {
            throw new DomainException('Record the reviewed tax treatment of software asset charges and disposals for this period and enter any applicable adjustments.');
        }
        $leaseCharges = [];
        foreach (['lease_interest', 'lease_depreciation'] as $subtype) {
            $amount = SupportedMinor::sum(array_column(array_filter($income['exp'],
                fn ($line) => $line['subtype'] === $subtype), 'balance_minor'));
            if ($amount !== 0) {
                $leaseCharges['book_'.$subtype.'_minor'] = $amount;
            }
        }
        if ($leaseCharges !== [] && ! isset($d['lease_treatment_reference'])) {
            throw new DomainException('Record the reviewed tax treatment of lease interest and right-of-use depreciation for this period and enter any applicable adjustments.');
        }
        $depreciation = SupportedMinor::amount(DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $company->id)->where('a.company_id', $company->id)->where('j.status', 'posted')->where('a.subtype', 'depreciation')->whereDate('j.entry_date', '>=', $d['period_start'])->whereDate('j.entry_date', '<=', $d['period_end'])->sum(DB::raw('l.debit_minor-l.credit_minor')));
        if ($d['profit_mode'] === 'ledger') {
            if ($company->base_currency !== 'NGN') {
                throw new DomainException('A foreign-functional-currency company must supply reviewed NGN tax amounts and its conversion basis.');
            }$profit = $income['profit_before_tax_minor'];
        } else {
            if (! isset($d['reviewed_profit'],$d['reviewed_depreciation']) || mb_strlen(trim($d['conversion_reason'] ?? '')) < 10) {
                throw new DomainException('Supply the reviewed NGN profit, depreciation and a clear reconciliation/conversion basis.');
            }$profit = Money::fromDecimal($d['reviewed_profit']);
            $depreciation = Money::fromDecimal($d['reviewed_depreciation']);
        }
        if ($depreciation < 0) {
            throw new DomainException('Negative net book depreciation needs source correction/review before the tax add-back.');
        }
        $addBack = $deductions = 0;
        $adjustments = [];
        foreach ($d['adjustments'] as $row) {
            $amount = Money::fromDecimal($row['amount']);
            if ($row['kind'] === 'add_back') {
                $addBack = SupportedMinor::sum([$addBack, $amount]);
            } else {
                $deductions = SupportedMinor::sum([$deductions, $amount]);
            }$adjustments[] = ['label' => $row['label'], 'kind' => $row['kind'], 'amount_minor' => $amount];
        }
        $adjusted = SupportedMinor::sum([$profit, $depreciation, $addBack, -$deductions]);
        $assessable = max(0, $adjusted);
        $currentLoss = max(0, -$adjusted);
        $lossBF = Money::fromDecimal($d['loss_brought_forward']);
        $lossUsed = min($lossBF, $assessable);
        $afterLoss = $assessable - $lossUsed;
        $allowance = 0;
        $schedule = [];
        $yearDays = $from->isLeapYear() ? 366 : 365;
        $periodNumerator = min($days, $yearDays);
        foreach ($d['assets'] as $row) {
            $cost = Money::fromDecimal($row['cost']);
            $prior = Money::fromDecimal($row['prior_allowances']);
            if ($prior > $cost) {
                throw new DomainException('Prior allowances cannot exceed qualifying cost.');
            }$residue = $cost - $prior;
            $rate = $policy['annual_rates'][$row['class']];
            $years = $policy['class_years'][$row['class']];
            $annual = 0;
            $reason = 'Not eligible: not in use, qualification unconfirmed, future acquisition or no residue.';
            if ($row['in_use'] && $row['qualifying_confirmed'] && $row['acquired_on'] <= $d['period_end'] && $residue > 0) {
                if ($row['pre_2026']) {
                    if ($row['acquired_on'] >= '2026-01-01') {
                        throw new DomainException('A transitional asset must have a pre-2026 acquisition date.');
                    }$remaining = max(1, $years - $row['prior_years']);
                    $annual = Money::proportion($residue, 1, $remaining);
                    $reason = 'Transitional residue spread over remaining statutory basis periods; final remaining period receives residue.';
                } else {
                    if ($row['acquired_on'] < '2026-01-01') {
                        throw new DomainException('Choose transitional treatment for pre-2026 expenditure.');
                    }$annual = Money::multiply($cost, $rate);
                    $reason = 'Current annual class rate on qualifying cost, capped to residue.';
                }
                $annual = min($residue, Money::proportion($annual, $periodNumerator, $yearDays));
                $annual = Money::proportion($annual, $row['taxable_use_percent'], 100);
            }
            $allowance = SupportedMinor::sum([$allowance, $annual]);
            $schedule[] = ['name' => $row['name'], 'class' => $row['class'], 'rate' => $rate, 'cost_minor' => $cost, 'prior_allowances_minor' => $prior, 'opening_residue_minor' => $residue, 'annual_allowance_minor' => $annual, 'initial_allowance_minor' => 0, 'closing_residue_minor' => $residue - $annual, 'notional_statistical_minor' => Money::multiply($cost, '0.01'), 'reason' => $reason];
        }
        $allowanceBF = Money::fromDecimal($d['allowance_brought_forward']);
        $pool = SupportedMinor::sum([$allowanceBF, $allowance]);
        $used = min($pool, $afterLoss);
        $taxable = $afterLoss - $used;
        $turnover = Money::fromDecimal($d['turnover']);
        $fixed = Money::fromDecimal($d['fixed_assets']);
        $small = $turnover <= $policy['small_turnover_minor'] && $fixed <= $policy['small_fixed_assets_minor'];
        $rate = $small ? $policy['small_cit_rate'] : $policy['cit_rate'];
        $cit = Money::multiply($taxable, $rate);
        $levy = $small ? 0 : Money::multiply($assessable, $policy['development_rate']);
        $minimumApplies = $turnover >= $policy['minimum_turnover_minor'];
        $net = SupportedMinor::sum([$profit, -Money::fromDecimal($d['franked_income']), -Money::fromDecimal($d['unrealised_net_gain'])]);
        $minimum = $minimumApplies ? Money::multiply(max(0, $net), $policy['minimum_effective_rate']) : 0;
        $covered = SupportedMinor::sum([$cit, $levy]);
        $topup = max(0, $minimum - $covered);

        return ['policy_version' => $d['policy_version'], 'policy' => $policy, 'policy_sha256' => hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR)), 'inputs' => $d, 'currency' => 'NGN', 'ledger_currency' => $company->base_currency, 'ledger_profit_minor' => $income['profit_minor'], 'accounting_profit_minor' => $profit, 'depreciation_add_back_minor' => $depreciation, 'other_add_back_minor' => $addBack, 'deductions_minor' => $deductions, 'adjustments' => $adjustments, 'adjusted_profit_minor' => $adjusted, 'assessable_profit_minor' => $assessable, 'loss_used_minor' => $lossUsed, 'loss_carried_forward_minor' => SupportedMinor::sum([$lossBF - $lossUsed, $currentLoss]), 'allowance_current_minor' => $allowance, 'allowance_available_minor' => $pool, 'allowance_used_minor' => $used, 'allowance_carried_forward_minor' => $pool - $used, 'taxable_profit_minor' => $taxable, 'classification' => $small ? 'small' : 'other', 'cit_rate' => $rate, 'cit_minor' => $cit, 'development_levy_minor' => $levy, 'education_tax_minor' => 0, 'minimum_applies' => $minimumApplies, 'minimum_net_income_minor' => $net, 'minimum_effective_amount_minor' => $minimum, 'minimum_top_up_minor' => $topup, 'tax_total_minor' => SupportedMinor::sum([$cit, $levy, $topup]), 'capital_allowances' => $schedule, 'source_fingerprint' => $this->ledgerFingerprint($company->id, $d['period_start'], $d['period_end']),
            'notes' => ['Report only: no tax journal, filing or payment is created.', 'Carry-forward inputs must be supported, unrecovered, same-trade balances. Prior asset allowances include accrued allowances; unutilised allowance is entered separately only once.', 'Depreciation is added back separately; do not duplicate it in other adjustments. Non-deductible expenses and exempt income require reviewed supporting labels.', 'Current ordinary-company policy has annual allowances and development levy; legacy initial/education/minimum-turnover rates are not applied.', 'Small-company thresholds use reviewed annual gross turnover and total fixed assets. Specialist/MNE/incentive computations require a separate policy.']]
            + ($softwareAmortisation === 0 ? [] : ['book_software_amortisation_minor' => $softwareAmortisation])
            + ($softwareImpairment === 0 ? [] : ['book_software_impairment_minor' => $softwareImpairment])
            + ($softwareDisposal ? ['software_disposal_present' => true] : [])
            + $leaseCharges;
    }

    private function validatedInput(array $input): array
    {
        $treatments = array_filter(validator($input, ['software_treatment_reference' => 'nullable|string|min:8|max:500',
            'lease_treatment_reference' => 'nullable|string|min:8|max:500'])->validate(), fn ($reference) => filled($reference));

        return $treatments + validator($input, ['policy_version' => ['required', Rule::in(array_keys($this->policies()))], 'period_start' => 'required|date_format:Y-m-d', 'period_end' => 'required|date_format:Y-m-d|after_or_equal:period_start', 'scope' => 'required|in:ordinary_resident_single_trade', 'turnover' => 'required|numeric|min:0', 'fixed_assets' => 'required|numeric|min:0', 'profit_mode' => 'required|in:ledger,reviewed_ngn', 'reviewed_profit' => 'nullable|numeric', 'reviewed_depreciation' => 'nullable|numeric|min:0', 'conversion_reason' => 'nullable|string|max:1000', 'loss_brought_forward' => 'required|numeric|min:0', 'allowance_brought_forward' => 'required|numeric|min:0', 'franked_income' => 'required|numeric|min:0', 'unrealised_net_gain' => 'required|numeric', 'adjustments' => 'present|array|max:100', 'adjustments.*' => 'required|array:kind,label,amount', 'adjustments.*.kind' => 'required|in:add_back,deduct', 'adjustments.*.label' => 'required|string|min:5|max:255', 'adjustments.*.amount' => 'required|numeric|min:0', 'assets' => 'present|array|max:200', 'assets.*' => 'required|array:name,class,cost,prior_allowances,prior_years,pre_2026,in_use,qualifying_confirmed,taxable_use_percent,acquired_on', 'assets.*.name' => 'required|string|max:255', 'assets.*.class' => 'required|integer|between:1,3', 'assets.*.cost' => 'required|numeric|min:0', 'assets.*.prior_allowances' => 'required|numeric|min:0', 'assets.*.prior_years' => 'required|integer|min:0|max:100', 'assets.*.pre_2026' => 'required|boolean', 'assets.*.in_use' => 'required|boolean', 'assets.*.qualifying_confirmed' => 'required|boolean', 'assets.*.taxable_use_percent' => 'required|integer|between:0,100', 'assets.*.acquired_on' => 'required|date_format:Y-m-d', 'confirmed' => 'required|accepted', 'loss_scope_confirmed' => 'required|accepted'])->validate();
    }

    private function inputFingerprint(array $input): string
    {
        $canonicalise = function (array $value) use (&$canonicalise): array {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $item = $canonicalise($item);
                }
            }

            return $value;
        };

        return hash('sha256', json_encode($canonicalise($input), JSON_THROW_ON_ERROR));
    }

    private function ledgerFingerprint(int $company, string $from, string $to): string
    {
        $hash = hash_init('sha256');
        foreach (DB::table('journal_entries')->where('company_id', $company)->where('status', 'posted')
            ->where(fn ($query) => $query->whereNull('source_type')->orWhereNotIn('source_type',
                [CurrentTaxPostings::PROVISION, CurrentTaxPostings::REVERSAL, DeferredTaxReviews::SOURCE]))
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)->orderBy('id')->cursor(['id', 'entry_date', 'posted_at']) as $entry) {
            hash_update($hash, json_encode($entry, JSON_THROW_ON_ERROR));
            foreach (DB::table('journal_lines')->where('journal_entry_id', $entry->id)->orderBy('id')->cursor(['account_id', 'debit_minor', 'credit_minor']) as $line) {
                hash_update($hash, json_encode($line, JSON_THROW_ON_ERROR));
            }
        }

        return hash_final($hash);
    }

    public function save(Company $company, User $actor, array $input): TaxReturn
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);
        $uuid = validator($input, ['calculation_uuid' => 'required|uuid'])->validate()['calculation_uuid'];
        $validated = $this->validatedInput($input);

        return DB::transaction(function () use ($company, $actor, $input, $uuid, $validated) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $prior = TaxReturn::where('calculation_uuid', $uuid)->first();
            if ($prior) {
                abort_unless($prior->company_id === $company->id, 404);
                if (! hash_equals($this->inputFingerprint($prior->calculation['inputs']), $this->inputFingerprint($validated))) {
                    throw new DomainException('This calculation reference already belongs to different reviewed inputs. Start a new calculation.');
                }

                return $prior;
            }$report = $this->calculate($company, $input);
            $saved = TaxReturn::create(['company_id' => $company->id, 'calculation_uuid' => $uuid, 'policy_version' => $report['policy_version'], 'type' => 'CIT / development levy', 'period_start' => $input['period_start'], 'period_end' => $input['period_end'], 'amount_minor' => $report['tax_total_minor'], 'status' => 'review_required', 'calculation' => $report]);
            app(AuditService::class)->record('tax.calculation_saved', $saved, [], ['policy_version' => $report['policy_version'], 'amount_minor' => $saved->amount_minor, 'source_fingerprint' => $report['source_fingerprint']], [], $company->id, $actor->id);

            return $saved->fresh();
        });
    }
}

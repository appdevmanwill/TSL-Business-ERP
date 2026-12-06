<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Payment;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\WithholdingEntry;
use App\Models\WithholdingRemittance;
use App\Models\WithholdingRule;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class WithholdingTax
{
    public function __construct(private AuditService $audit, private PeriodLockService $periods, private WithholdingRemittanceHistory $history) {}

    public function controls(int $companyId): Builder
    {
        $vat = TaxCode::where('company_id', $companyId);

        return Account::where('company_id', $companyId)->where('active', true)->where('subtype', 'tax')
            ->whereIn('type', ['asset', 'liability'])->whereNotIn('code', ['1150', '2100'])
            ->whereNotIn('id', (clone $vat)->whereNotNull('input_account_id')->select('input_account_id'))
            ->whereNotIn('id', $vat->whereNotNull('output_account_id')->select('output_account_id'));
    }

    public function publish(Company $company, User $actor, array $data): WithholdingRule
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);
        $rate = Money::fromDecimal($data['rate_percent'], 6);
        if ($rate <= 0 || $rate >= 100000000) {
            throw new DomainException('The confirmed withholding rate must be above 0% and below 100%.');
        }

        return DB::transaction(function () use ($company, $actor, $data, $rate) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $account = $this->control($company->id, (int) $data['account_id'], $data['direction']);
            $code = strtoupper($data['code']);
            $overlap = WithholdingRule::where('company_id', $company->id)->where('code', $code)->where('direction', $data['direction'])
                ->whereDate('effective_from', '<=', $data['effective_to'] ?? '9999-12-31')
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $data['effective_from']))
                ->lockForUpdate()->first(['id']);
            if ($overlap) {
                throw new DomainException('A version of this rule already covers the selected dates. End its validity before publishing the next version.');
            }
            $rule = WithholdingRule::create([
                'company_id' => $company->id, 'account_id' => $account->id, 'code' => $code, 'name' => $data['name'],
                'direction' => $data['direction'], 'authority' => $data['authority'], 'rate' => Money::toDecimal($rate, 8),
                'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
                'policy_reference' => $data['policy_reference'], 'approved_by' => $actor->id,
            ]);
            $this->audit->record('tax.withholding.rule_published', $rule, after: $rule->only([
                'code', 'direction', 'account_id', 'effective_from', 'effective_to', 'rate', 'authority',
            ]), companyId: $company->id, userId: $actor->id);

            return $rule;
        }, 3);
    }

    public function end(Company $company, User $actor, WithholdingRule $rule, string $date): void
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);
        DB::transaction(function () use ($company, $actor, $rule, $date) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $rule = WithholdingRule::where('company_id', $company->id)->lockForUpdate()->findOrFail($rule->id);
            $before = $rule->effective_to?->toDateString();
            if ($date < $rule->effective_from->toDateString() || ($before !== null && $date >= $before)
                || WithholdingEntry::where('company_id', $company->id)->where('withholding_rule_id', $rule->id)
                    ->whereDate('deducted_on', '>', $date)->exists()) {
                throw new DomainException('End the rule within its validity without excluding any posted deduction.');
            }
            $rule->update(['effective_to' => $date]);
            $this->audit->record('tax.withholding.rule_ended', $rule, ['effective_to' => $before], ['effective_to' => $date],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    /**
     * The preparer supplies the approved rule, eligible basis and evidence.
     * Amounts and journal lines come from the saved rule and the settlement.
     */
    public function allocation(Company $company, Payment $payment, BusinessDocument $document, array $input, int $grossMinor): array
    {
        $date = $payment->payment_date->toDateString();
        $rule = WithholdingRule::where('company_id', $company->id)->where('direction', $payment->direction)
            ->whereNotNull('approved_by')->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->sharedLock()->find((int) ($input['rule_id'] ?? 0));
        if (! $rule) {
            throw new DomainException('Choose a company withholding rule approved for the direction and settlement date.');
        }
        $account = $this->control($company->id, $rule->account_id, $payment->direction);
        $reference = trim($input['evidence_reference'] ?? '');
        $basis = SupportedMinor::amount($input['basis_minor'] ?? 0);
        $priorBasis = SupportedMinor::amount(WithholdingEntry::join('payment_allocations', 'payment_allocations.id', '=', 'withholding_entries.payment_allocation_id')
            ->where('withholding_entries.company_id', $company->id)->where('payment_allocations.business_document_id', $document->id)
            ->selectRaw('COALESCE(SUM(basis_minor), 0) AS basis')->sharedLock()->value('basis'));
        if ($basis <= 0 || $basis > $grossMinor || $basis > $document->total_minor - $document->tax_minor - $priorBasis) {
            throw new DomainException('The eligible withholding basis must fit the gross settlement and the remaining invoice or bill value excluding VAT.');
        }
        if ($reference === '' || mb_strlen($reference) > 160) {
            throw new DomainException('Record the withholding calculation or customer deduction evidence reference.');
        }
        $amount = Money::multiply($basis, $rule->rate);
        if ($amount <= 0 || $amount >= $grossMinor) {
            throw new DomainException('Withholding must round to a positive amount below the gross settlement.');
        }
        $needsRate = $document->currency !== $payment->currency && $document->currency !== $company->base_currency;
        if ($needsRate && empty($input['exchange_rate'])) {
            throw new DomainException('Enter the documented conversion rate for the withholding currency.');
        }
        $rate = $document->currency === $company->base_currency ? '1' : ($needsRate ? (string) $input['exchange_rate'] : (string) $payment->exchange_rate);
        Money::assertCurrencyRate($company->base_currency, $document->currency, $rate);
        $base = Money::baseAmount($amount, $rate);
        if ($base <= 0) {
            throw new DomainException('Withholding rounds to zero in the functional currency.');
        }

        return ['withholding_rule_id' => $rule->id, 'account_id' => $account->id, 'direction' => $payment->direction,
            'authority' => $rule->authority, 'currency' => $document->currency, 'deducted_on' => $date, 'basis_minor' => $basis,
            'amount_minor' => $amount, 'base_amount_minor' => $base, 'exchange_rate' => $rate, 'evidence_reference' => $reference,
            'rule_snapshot' => ['code' => $rule->code, 'name' => $rule->name, 'rate' => $rule->rate,
                'policy_reference' => $rule->policy_reference, 'effective_from' => $rule->effective_from->toDateString(),
                'effective_to' => $rule->effective_to?->toDateString(), 'approved_by' => $rule->approved_by]];
    }

    public function remit(Company $company, User $actor, array $data): WithholdingRemittance
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
        if ($data['date'] > $company->localNow()->toDateString()) {
            throw new DomainException('Record the actual authority remittance date through today.');
        }
        $ids = array_values(array_unique(array_map('intval', $data['deductions'])));

        return DB::transaction(function () use ($company, $actor, $data, $ids) {
            $this->periods->assertOpen($company->id, $data['date']);
            $entries = WithholdingEntry::where('company_id', $company->id)->whereIn('id', $ids)
                ->where('direction', 'payment')->orderBy('id')->lockForUpdate()->get();
            if ($entries->isEmpty() || $entries->count() !== count($ids) || $entries->pluck('authority')->unique()->count() !== 1
                || $entries->pluck('currency')->unique()->count() !== 1 || $entries->contains(fn ($entry) => $entry->deducted_on->toDateString() > $data['date'])) {
                throw new DomainException('Choose unremitted supplier deductions in one currency for one authority, through the remittance date.');
            }
            $used = $this->history->usedForPosting($company->id, $ids, $data['date']);
            $balances = $entries->mapWithKeys(fn ($entry) => [$entry->id => [
                'amount_minor' => SupportedMinor::difference($entry->amount_minor, $used[$entry->id]['amount_minor'] ?? 0),
                'base_amount_minor' => SupportedMinor::difference($entry->base_amount_minor, $used[$entry->id]['base_amount_minor'] ?? 0),
            ]]);
            if ($balances->contains(fn ($row) => $row['amount_minor'] <= 0 || $row['base_amount_minor'] < 0)) {
                throw new DomainException('Choose supplier deductions that still have an unremitted balance.');
            }
            $first = $entries->first();
            $reference = trim($data['evidence_reference']);
            if (WithholdingRemittance::where('company_id', $company->id)->where('authority', $first->authority)
                ->where('evidence_reference', $reference)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This authority remittance reference is already recorded.');
            }
            $amount = SupportedMinor::sum($balances->pluck('amount_minor'));
            if ($amount !== Money::fromDecimal($data['amount'])) {
                throw new DomainException('The amount on the authority receipt must equal the selected deductions’ outstanding balances.');
            }
            Money::assertCurrencyRate($company->base_currency, $first->currency, $data['exchange_rate']);
            $baseAmount = Money::baseAmount($amount, $data['exchange_rate']);
            if ($baseAmount <= 0) {
                throw new DomainException('Remittance rounds to zero in the functional currency.');
            }
            $cash = Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')
                ->whereIn('subtype', ['cash', 'bank'])->find($data['cash_account_id']);
            if (! $cash) {
                throw new DomainException('Choose an active company cash or bank account.');
            }
            $carrying = SupportedMinor::sum($balances->pluck('base_amount_minor'));
            $lines = [['account_id' => $cash->id, 'debit_minor' => 0, 'credit_minor' => $baseAmount, 'memo' => 'Withholding remittance']];
            foreach ($entries->groupBy('account_id') as $accountId => $group) {
                $account = $this->control($company->id, (int) $accountId, 'payment');
                $amountToClear = SupportedMinor::sum($balances->only($group->modelKeys())->pluck('base_amount_minor'));
                if ($amountToClear > 0) {
                    $lines[] = ['account_id' => $account->id, 'debit_minor' => $amountToClear, 'credit_minor' => 0,
                        'memo' => 'Clear supplier withholding payable'];
                }
            }
            $difference = SupportedMinor::difference($baseAmount, $carrying);
            if ($difference !== 0) {
                $lines[] = ['account_id' => app(NativeBankLedger::class)->fxAccount($company->id)->id, 'debit_minor' => max(0, $difference),
                    'credit_minor' => max(0, -$difference), 'memo' => 'Realized withholding settlement FX'];
            }
            $remittance = WithholdingRemittance::create([
                'company_id' => $company->id, 'cash_account_id' => $cash->id, 'authority' => $first->authority, 'evidence_reference' => $reference,
                'currency' => $first->currency, 'exchange_rate' => $data['exchange_rate'], 'amount_minor' => $amount,
                'base_amount_minor' => $baseAmount, 'remittance_date' => $data['date'], 'posted_by' => $actor->id,
            ]);
            $journal = app(JournalService::class)->post($company->id, $data['date'], 'Withholding remittance · '.$reference, $lines,
                'withholding_remittance', $remittance->id, $actor->id, ['currency' => $first->currency, 'exchange_rate' => $remittance->exchange_rate],
                bankMovements: [$cash->id => ['currency' => $first->currency, 'amount_minor' => -$amount]]);
            DB::table('withholding_remittance_items')->insert($entries->map(fn (WithholdingEntry $entry) => [
                'remittance_id' => $remittance->id, 'deduction_id' => $entry->id,
                'amount_minor' => $balances[$entry->id]['amount_minor'] === $entry->amount_minor ? null : $balances[$entry->id]['amount_minor'],
                'base_amount_minor' => $balances[$entry->id]['amount_minor'] === $entry->amount_minor ? null : $balances[$entry->id]['base_amount_minor'],
            ])->all());
            foreach ($entries->whereNull('withholding_remittance_id') as $entry) {
                $entry->update(['withholding_remittance_id' => $remittance->id]);
            }
            $this->audit->record('tax.withholding.remitted', $remittance, after: ['journal_no' => $journal->entry_no, 'currency' => $first->currency,
                'amount_minor' => $amount, 'deduction_count' => $entries->count()], companyId: $company->id, userId: $actor->id);

            return $remittance;
        }, 3);
    }

    private function control(int $companyId, int $accountId, string $direction): Account
    {
        $type = match ($direction) {
            'receipt' => 'asset',
            'payment' => 'liability',
            default => throw new DomainException('Choose customer or supplier withholding.'),
        };
        $account = $this->controls($companyId)->where('type', $type)->find($accountId);
        if (! $account) {
            throw new DomainException('Choose an active, dedicated withholding control account with the correct asset or liability type.');
        }

        return $account;
    }
}

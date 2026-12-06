<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\SupplierRecovery;
use App\Models\SupplierRecoverySettlement;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class SupplierRecoveries
{
    public function __construct(private AuditService $audit, private PeriodLockService $periods) {}

    public function policy(int $companyId, bool $lock = false): ?object
    {
        return DB::table('supplier_recovery_policies')->where('company_id', $companyId)
            ->when($lock, fn ($query) => $query->sharedLock())->first();
    }

    public function eligibleAccounts(int $companyId): Builder
    {
        $inventory = InventoryAccountingPolicy::forCompany($companyId);
        $excluded = $inventory ? array_values($inventory->only(InventoryAccountingPolicy::ACCOUNTS)) : [];

        return Account::where('company_id', $companyId)->where('active', true)->where('type', 'asset')
            ->whereNotIn('code', ['1000', '1100', '1150', '1200', '1250', '1260', '1500', '1510'])
            ->where(fn ($query) => $query->whereNull('subtype')->orWhereNotIn('subtype',
                ['cash', 'bank', 'inventory', 'receivable', 'tax', 'staff_advance', 'dispatched_inventory', 'fixed_asset', 'accumulated_depreciation']))
            ->whereNotIn('id', $excluded)->whereNotExists(fn ($query) => $query->from('journal_lines')->whereColumn('journal_lines.account_id', 'accounts.id'));
    }

    public function canConfigure(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'journals.post') && app(FinanceReviewSettings::class)->canManage($company, $actor);
    }

    public function configure(Company $company, User $actor, int $accountId, string $reference): void
    {
        abort_unless($this->canConfigure($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $accountId, $reference) {
            AnnualFinancialBudget::lockCompany($company->id);
            Account::where('company_id', $company->id)->lockForUpdate()->findOrFail($accountId);
            if ($this->policy($company->id) || ! $this->eligibleAccounts($company->id)->whereKey($accountId)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Choose a dedicated asset account without journal history. The recovery policy is fixed once activated.');
            }
            DB::table('supplier_recovery_policies')->insert(['company_id' => $company->id, 'account_id' => $accountId,
                'reference' => $reference, 'activated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record('supplier_recovery.policy_activated', $company, after: ['account_id' => $accountId, 'reference' => $reference],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function billCarrying(BusinessDocument $bill): int
    {
        $carrying = SupportedMinor::amount($bill->metadata['base_balance_minor'] ??
            SupportedMinor::difference($bill->metadata['base_total_minor'] ?? Money::baseAmount($bill->total_minor, $bill->exchange_rate),
                $bill->allocations()->sum('base_allocated_minor')));
        if ($carrying < 0 || ($bill->balance_minor === 0 && $carrying !== 0)) {
            throw new DomainException('Review the original bill carrying balance before applying a supplier credit.');
        }

        return $carrying;
    }

    public function creditPlan(BusinessDocument $bill, int $total): array
    {
        $ap = min($bill->balance_minor, $total);
        $excess = SupportedMinor::difference($total, $ap);
        $policy = $excess ? $this->policy($bill->company_id, lock: true) : null;
        if ($excess && ! $policy) {
            throw new DomainException('Finance must activate a dedicated supplier recovery ledger before preparing this credit.');
        }

        return ['ap_minor' => $ap, 'base_ap_minor' => $ap ? Money::proportion($this->billCarrying($bill), $ap, $bill->balance_minor) : 0,
            'recovery_minor' => $excess, 'base_recovery_minor' => Money::baseAmount($excess, $bill->exchange_rate),
            'policy_id' => $policy ? (int) $policy->id : null, 'account_id' => $policy ? (int) $policy->account_id : null];
    }

    public function recognize(BusinessDocument $credit, array $plan, int $actorId): array
    {
        $claim = SupplierRecovery::create([
            'company_id' => $credit->company_id, 'business_document_id' => $credit->id, 'contact_id' => $credit->contact_id,
            'currency' => $credit->currency, 'policy_id' => $plan['policy_id'],
            'amount_minor' => $plan['recovery_minor'], 'remaining_minor' => $plan['recovery_minor'],
            'base_amount_minor' => $plan['base_recovery_minor'], 'base_remaining_minor' => $plan['base_recovery_minor'],
        ]);
        $this->audit->record('supplier_recovery.recognized', $claim, after: ['amount_minor' => $claim->amount_minor, 'currency' => $claim->currency],
            companyId: $claim->company_id, userId: $actorId);

        return ['account_id' => $plan['account_id'], 'debit_minor' => $claim->base_amount_minor, 'credit_minor' => 0, 'memo' => 'Supplier recovery'];
    }

    public function canPrepare(User $actor, int $companyId): bool
    {
        return $actor->hasPermission($companyId, 'payments.view')
            && ($actor->hasPermission($companyId, 'payments.prepare') || $actor->hasPermission($companyId, 'payments.post'));
    }

    public function canReview(User $actor, int $companyId): bool
    {
        return $actor->hasPermission($companyId, 'payments.view') && $actor->hasPermission($companyId, 'payments.post')
            && $actor->hasPermission($companyId, 'journals.post');
    }

    public function prepare(Company $company, User $actor, SupplierRecovery $recovery, array $data): SupplierRecoverySettlement
    {
        abort_unless($this->canPrepare($actor, $company->id), 403);

        return DB::transaction(function () use ($company, $actor, $recovery, $data) {
            AnnualFinancialBudget::lockCompany($company->id);
            $recovery = SupplierRecovery::where('company_id', $company->id)->lockForUpdate()->findOrFail($recovery->id);
            $draft = new SupplierRecoverySettlement([
                'company_id' => $company->id, 'supplier_recovery_id' => $recovery->id, 'kind' => $data['kind'],
                'prepared_by' => $actor->id, 'status' => 'pending', 'settled_on' => $data['settled_on'], 'reference' => $data['reference'],
                'reference_key' => ProcurementService::referenceKey($data['reference']),
                'amount_minor' => Money::fromDecimal($data['amount']), 'target_minor' => Money::fromDecimal($data['target_amount']),
                'bank_account_id' => $data['kind'] === 'refund' ? $data['bank_account_id'] : null,
                'exchange_rate' => $data['kind'] === 'refund' ? $data['exchange_rate'] : null,
                'target_bill_id' => $data['kind'] === 'offset' ? $data['target_bill_id'] : null,
            ]);
            if (SupplierRecoverySettlement::where('company_id', $company->id)->where('reference_key', $draft->reference_key)
                ->where(fn ($query) => $query->where('supplier_recovery_id', $recovery->id)->when($draft->bank_account_id,
                    fn ($bank) => $bank->orWhere('bank_account_id', $draft->bank_account_id)))->lockForUpdate()->first(['id'])) {
                throw new DomainException('This supplier settlement reference is already recorded.');
            }
            $plan = $this->settlementPlan($company, $recovery, $draft);
            $draft->fill(['base_amount_minor' => $plan['carrying'], 'target_base_minor' => $plan['target_base'], 'review_sha256' => $plan['digest']])->save();
            $this->audit->record('supplier_recovery.settlement_prepared', $draft, after: $draft->only(['kind', 'amount_minor', 'reference']),
                companyId: $company->id, userId: $actor->id);

            return $draft;
        }, 3);
    }

    public function review(Company $company, User $actor, SupplierRecovery $recovery, SupplierRecoverySettlement $settlement, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($actor, $company->id), 403);
        DB::transaction(function () use ($company, $actor, $recovery, $settlement, $approve, $note) {
            AnnualFinancialBudget::lockCompany($company->id);
            $recovery = SupplierRecovery::where('company_id', $company->id)->lockForUpdate()->findOrFail($recovery->id);
            $settlement = $recovery->settlements()->where('company_id', $company->id)->lockForUpdate()->findOrFail($settlement->id);
            abort_if(! $settlement->prepared_by || $settlement->prepared_by === $actor->id, 403, 'A different user must review the supplier settlement.');
            if ($settlement->status !== 'pending') {
                throw new DomainException('This supplier settlement has already been reviewed.');
            }
            $journalId = null;
            if ($approve) {
                $preparer = User::find($settlement->prepared_by);
                if (! $preparer || ! $this->canPrepare($preparer, $company->id)) {
                    throw new DomainException('The preparer no longer has payment access. Decline and prepare the settlement again.');
                }
                $plan = $this->settlementPlan($company, $recovery, $settlement);
                if (! hash_equals($settlement->review_sha256, $plan['digest'])) {
                    throw new DomainException('The balances or destination changed. Decline and prepare the settlement again.');
                }
                $journalId = app(JournalService::class)->post($company->id, $settlement->settled_on->toDateString(),
                    'Supplier recovery settlement '.$settlement->id, $plan['lines'], 'supplier_recovery_settlement', $settlement->id, $actor->id,
                    ['reference' => $settlement->reference], $plan['bank_movements'], $plan['bank_lines'])->id;
                $recovery->update(['remaining_minor' => $recovery->remaining_minor - $settlement->amount_minor,
                    'base_remaining_minor' => $recovery->base_remaining_minor - $plan['carrying']]);
                if ($bill = $plan['bill']) {
                    $remaining = $bill->balance_minor - $settlement->target_minor;
                    $bill->update(['balance_minor' => $remaining, 'status' => $remaining ? 'posted' : 'paid',
                        'metadata' => array_merge($bill->metadata ?? [], ['base_balance_minor' => $this->billCarrying($bill) - $plan['target_base']])]);
                }
            }
            $settlement->update(['status' => $approve ? 'posted' : 'declined', 'journal_entry_id' => $journalId,
                'reference_key' => $approve ? $settlement->reference_key : null,
                'reviewed_by' => $actor->id, 'review_note' => $note, 'reviewed_at' => now()]);
            $this->audit->record('supplier_recovery.settlement_'.$settlement->status, $settlement, after: $settlement->only(['status', 'journal_entry_id']),
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function settlementPlan(Company $company, SupplierRecovery $recovery, SupplierRecoverySettlement $settlement): array
    {
        $date = $settlement->settled_on->toDateString();
        $credit = $recovery->credit()->where('company_id', $company->id)->firstOrFail();
        if ($date > $company->localNow()->toDateString() || $settlement->settled_on->lt($credit->issue_date)
            || $settlement->amount_minor <= 0 || $settlement->amount_minor > $recovery->remaining_minor || $settlement->target_minor <= 0) {
            throw new DomainException('Use a positive amount within the supplier recovery balance and a date from the credit through today.');
        }
        $this->periods->assertOpen($company->id, $date);
        $policy = $this->policy($company->id, lock: true);
        $carrying = Money::proportion($recovery->base_remaining_minor, $settlement->amount_minor, $recovery->remaining_minor);
        $bill = null;
        $targetBefore = null;
        $movements = [];
        if ($settlement->kind === 'refund') {
            $bank = BankAccount::lockDedicated($company->id, [(int) $settlement->bank_account_id])->sole();
            $currency = $bank->currency;
            $accountId = (int) $bank->ledger_account_id;
            Money::assertCurrencyRate($company->base_currency, $currency, $settlement->exchange_rate);
            $targetBase = Money::baseAmount($settlement->target_minor, $settlement->exchange_rate);
            $movements = [$accountId => ['currency' => $currency, 'amount_minor' => $settlement->target_minor]];
        } else {
            $bill = BusinessDocument::where('company_id', $company->id)->where('contact_id', $recovery->contact_id)
                ->where('type', 'bill')->where('status', 'posted')->lockForUpdate()->findOrFail($settlement->target_bill_id);
            $carriedBill = $this->billCarrying($bill);
            if ($bill->issue_date->lt($credit->issue_date) || $bill->issue_date->gt($settlement->settled_on)
                || $bill->id === $credit->source_document_id || $settlement->target_minor > $bill->balance_minor) {
                throw new DomainException('Choose a later outstanding bill from the same supplier with enough unpaid balance.');
            }
            $currency = $bill->currency;
            $accountId = $this->account($company->id, '2000');
            $targetBase = Money::proportion($carriedBill, $settlement->target_minor, $bill->balance_minor);
            $targetBefore = [$bill->balance_minor, $carriedBill];
        }
        if ($currency === $recovery->currency && $settlement->target_minor !== $settlement->amount_minor) {
            throw new DomainException('Amounts must be equal when the recovery and destination use the same currency.');
        }
        if ($targetBase <= 0 || ! $policy || (int) $policy->id !== (int) $recovery->policy_id) {
            throw new DomainException('The destination must have a positive functional amount and the matching recovery policy.');
        }
        $fx = SupportedMinor::difference($targetBase, $carrying);
        $lines = [['account_id' => $accountId, 'debit_minor' => $targetBase, 'credit_minor' => 0]];
        if ($carrying > 0) {
            $lines[] = ['account_id' => $policy->account_id, 'debit_minor' => 0, 'credit_minor' => $carrying];
        }
        if ($fx !== 0) {
            $lines[] = ['account_id' => $this->account($company->id, '6900'), 'debit_minor' => max(-$fx, 0), 'credit_minor' => max($fx, 0),
                'memo' => 'Realized FX on supplier recovery'];
        }
        $booked = NativeBankLedger::bookedAmounts(app(NativeBankLedger::class)->project($company->id, $date, $lines, $movements));
        $digest = hash('sha256', json_encode([$credit->id, $settlement->kind, $date, $settlement->reference,
            $settlement->amount_minor, $settlement->target_minor, $recovery->remaining_minor, $recovery->base_remaining_minor,
            $recovery->currency, $currency, $settlement->bank_account_id, $settlement->exchange_rate, $bill?->id, $targetBefore,
            $carrying, $targetBase, $booked], JSON_THROW_ON_ERROR));

        return ['carrying' => $carrying, 'target_base' => $targetBase, 'bill' => $bill,
            'lines' => $lines, 'bank_movements' => $movements, 'bank_lines' => $booked, 'digest' => $digest];
    }

    public function assertJournalAccounts(int $companyId, array $lines, ?string $source, ?int $sourceId): void
    {
        $policy = $this->policy($companyId, lock: true);
        if (! $policy) {
            return;
        }
        $protected = array_values(array_filter($lines, fn ($line) => $line['account_id'] === (int) $policy->account_id));
        if ($protected === []) {
            return;
        }
        $recognized = $source === 'business_document' ? SupplierRecovery::where('company_id', $companyId)->where('policy_id', $policy->id)
            ->where('business_document_id', $sourceId)->whereHas('credit', fn ($query) => $query->where('status', 'approved')->whereNotNull('inventory_supplier_return_id'))
            ->value('base_amount_minor') : null;
        $settled = $source === 'supplier_recovery_settlement' ? SupplierRecoverySettlement::where('company_id', $companyId)
            ->where('status', 'pending')->whereNull('journal_entry_id')->whereKey($sourceId)->value('base_amount_minor') : null;
        if (count($protected) !== 1
            || $protected[0]['debit_minor'] !== (int) $recognized || $protected[0]['credit_minor'] !== (int) $settled
            || ($recognized === null && $settled === null)) {
            throw new DomainException('Post to the supplier recovery ledger through a linked credit or reviewed supplier settlement.');
        }
    }

    private function account(int $companyId, string $code): int
    {
        return (int) Account::where('company_id', $companyId)->where('active', true)->where('code', $code)->firstOrFail()->id;
    }
}

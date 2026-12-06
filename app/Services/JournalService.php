<?php

namespace App\Services;

use App\Domain\Accounting\LedgerInvariant;
use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\AccountingActionRequest;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\VatRemittanceReview;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class JournalService
{
    public function __construct(private SequenceService $seq, private PeriodLockService $periods, private AuditService $audit, private AccountingActionReview $review, private NativeBankLedger $nativeBanks) {}

    public function post(int $companyId, string $date, string $description, array $lines, ?string $sourceType = null, ?int $sourceId = null, ?int $userId = null, array $meta = [], array $bankMovements = [], ?array $expectedBankLines = null): JournalEntry
    {
        return DB::transaction(function () use ($companyId, $date, $description, $lines, $sourceType, $sourceId, $userId, $meta, $bankMovements, $expectedBankLines) {
            $this->periods->assertOpen($companyId, $date);
            $description = trim($description);
            if ($description === '' || mb_strlen($description) > 255) {
                throw new DomainException('Journal description must contain between 1 and 255 characters.');
            }
            $clean = [];
            $accountIds = [];
            foreach ($lines as $line) {
                if (! is_array($line) || ! isset($line['account_id']) || ! filter_var($line['account_id'], FILTER_VALIDATE_INT) || (int) $line['account_id'] <= 0) {
                    throw new DomainException('Each journal line requires a valid account.');
                }
                $accountIds[] = (int) $line['account_id'];
            }
            $accounts = Account::where('company_id', $companyId)->whereKey(array_values(array_unique($accountIds)))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $purchaseScopes = null;
            foreach ($lines as $line) {
                foreach (['debit_minor', 'credit_minor'] as $key) {
                    $value = $line[$key] ?? 0;
                    if ((! is_int($value) && ! (is_string($value) && preg_match('/^\d+$/D', $value))) || strlen((string) $value) > 16 || (int) $value < 0 || (int) $value > Money::MAX_MINOR) {
                        throw new DomainException('Journal amounts must be nonnegative integer minor units.');
                    }
                    $line[$key] = (int) $value;
                }
                $account = $accounts->get((int) $line['account_id']) ?? throw (new ModelNotFoundException)->setModel(Account::class);
                if (! $account->active) {
                    throw new DomainException('Inactive account: '.$account->code);
                }
                if ($account->subtype === 'staff_advance' && $sourceType !== 'staff_expense') {
                    throw new DomainException('Post to the staff advance ledger through the staff expense workflow.');
                }
                if ($sourceType === 'manual_journal' && ($meta['enforce_control_accounts'] ?? false) === true) {
                    $blockedControl = match ($account->subtype) {
                        'receivable' => 'Post to Accounts Receivable through customer invoices, credit notes, or receipts instead of a manual journal.',
                        'payable' => 'Post to Accounts Payable through supplier bills, credit notes, or vendor payments instead of a manual journal.',
                        'tax' => 'Post VAT movements through taxable documents, quick transactions, or tax filings instead of a manual journal.',
                        'withholding_payable', 'withholding_receivable' => 'Post withholding tax movements through the Withholding Tax workflow instead of a manual journal.',
                        default => null,
                    };
                    if ($blockedControl !== null) {
                        throw new DomainException($blockedControl);
                    }
                }
                $values = [
                    'account_id' => $account->id,
                    'debit_minor' => $line['debit_minor'],
                    'credit_minor' => $line['credit_minor'],
                    'memo' => isset($line['memo']) ? mb_substr((string) $line['memo'], 0, 255) : null,
                ];
                if (isset($line['purchase_bill_match_order_id'])) {
                    $allocationId = $line['purchase_bill_match_order_id'];
                    $purchaseScopes ??= app(ProcurementBillMatcher::class)->journalAllocations($companyId, $sourceType, $sourceId);
                    $allocation = $purchaseScopes[$allocationId] ?? throw new DomainException('Use a recorded purchase order allocation from the journal source.');
                    $values['purchase_bill_match_order_id'] = $allocation->id;
                    $line = array_intersect_key((array) $allocation, array_flip(FinancialDimensions::FIELDS));
                }
                $clean[] = $values + app(FinancialDimensions::class)->attributes($companyId, $line, active: false);
            }
            app(InventoryBillAccounting::class)->assertJournalAccounts($companyId, $clean, $sourceType, $sourceId, $date);
            app(SupplierRecoveries::class)->assertJournalAccounts($companyId, $clean, $sourceType, $sourceId);
            app(ContractAccounting::class)->assertJournal($companyId, $clean, $sourceType, $sourceId);
            if ($sourceType === ContractAdvances::SOURCE) {
                app(ContractAdvances::class)->assertJournal($companyId, $clean, $sourceId, $date);
            }
            app(ContractFulfilment::class)->assertSourceCorrection($companyId, $sourceType, $sourceId, $meta, $date);
            app(ContractFulfilment::class)->assertJournal($companyId, $clean, $accounts, $sourceType, $sourceId, $date);
            app(PayrollRegister::class)->assertJournal($companyId, $clean, $sourceType, $sourceId);
            SoftwareIntangibles::assertPosting($clean, $accounts, $sourceType);
            LeaseAccounting::assertPosting($clean, $accounts, $sourceType);
            DeferredTaxReviews::assertJournal($companyId, $date, $clean, $accounts, $sourceType, $sourceId);
            if (in_array($sourceType, CurrentTaxSettlements::SOURCES, true)) {
                app(CurrentTaxSettlements::class)->assertJournal($companyId, $date, $clean, $sourceType, $sourceId, $meta, $bankMovements, $expectedBankLines);
            } else {
                CurrentTaxPostings::assertJournal($companyId, $date, $clean, $accounts, $sourceType, $sourceId, $meta);
            }
            $historicalCarrying = $sourceType === BankCarryingReplay::ADJUSTMENT || ($sourceType === 'bank_revaluation' && ($meta['historical_carrying'] ?? false));
            if ($historicalCarrying) {
                app(BankCarryingReplay::class)->assertPosting($companyId, $date, $sourceType, $sourceId, $userId, $clean, $bankMovements);
            }
            $originalCount = count($clean);
            $clean = $this->nativeBanks->project($companyId, $date, $clean, $bankMovements, lock: true, sourceType: $sourceType,
                preserveCarrying: in_array($sourceType, ['quick_transaction_reversal', 'bank_transfer_reversal'], true)
                    || ($sourceType === 'bank_transfer' && ($meta['same_currency'] ?? false)), historicalCarrying: $historicalCarrying);
            if (count($clean) > $originalCount && in_array($sourceType, ['payment', 'quick_transaction', 'withholding_remittance', CurrentTaxSettlements::POSTING], true)) {
                $meta['cash_fx_minor'] = SupportedMinor::sum(array_map(
                    fn ($line) => SupportedMinor::difference($line['credit_minor'], $line['debit_minor']),
                    array_slice($clean, $originalCount)
                ));
            }
            if ($expectedBankLines !== null && $expectedBankLines !== NativeBankLedger::bookedAmounts($clean)) {
                throw new DomainException('The bank carrying amount changed. Review the payment again before posting.');
            }
            $totals = LedgerInvariant::assertBalanced($clean);
            if ($totals['debit_minor'] > Money::MAX_MINOR || $totals['credit_minor'] > Money::MAX_MINOR) {
                throw new DomainException('Journal total exceeds the supported monetary range.');
            }
            $entry = JournalEntry::create([
                'company_id' => $companyId,
                'entry_no' => $this->seq->next($companyId, 'journal', 'JRN-'),
                'entry_date' => $date,
                'description' => $description,
                'status' => 'draft',
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reverses_entry_id' => match ($sourceType) {
                    'journal_reversal', 'bank_transfer_reversal' => $sourceId,
                    'staff_expense', LabourAllocations::REVERSAL, PayrollRegister::REVERSAL, PayrollSettlements::RETURN,
                    CurrentTaxPostings::REVERSAL, CurrentTaxSettlements::REVERSAL,
                    WithholdingRemittanceReturns::SOURCE => $meta['corrects_journal_id'] ?? null,
                    default => null,
                },
                'created_by' => $userId,
                'metadata' => $meta,
            ]);
            foreach ($clean as $line) {
                $entry->lines()->create($line);
            }
            $entry->update(['status' => 'posted', 'posted_by' => $userId, 'posted_at' => now()]);
            $this->audit->record('journal.posted', $entry, [], $totals, $meta, $companyId, $userId);

            return $entry->load('lines.account');
        });
    }

    public function reverse(JournalEntry $entry, string $date, string $reason, ?int $userId = null, ?int $reviewId = null, ?string $revision = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $reason, $userId, $reviewId, $revision) {
            if ($entry->source_type === 'bank_transfer') {
                $this->periods->assertOpen($entry->company_id, $date);
                app(BankCarryingReplay::class)->lockScope(Company::findOrFail($entry->company_id));
            }
            $entry = JournalEntry::where('company_id', $entry->company_id)->lockForUpdate()->findOrFail($entry->id);
            $approval = $this->review->authorize($entry, AccountingActionRequest::JOURNAL_REVERSAL, $userId, $date, $reason, $reviewId, $revision);
            if ($entry->status !== 'posted' || $entry->reversal()->exists()) {
                throw new DomainException('Journal cannot be reversed.');
            }
            if (! in_array($entry->source_type, JournalEntry::REVERSIBLE_SOURCES, true)) {
                throw new DomainException('Use the originating workflow to correct source transactions; direct reversal would break its balances.');
            }
            LabourAllocations::assertSourceReversible($entry, $date);
            SoftwareIntangibles::assertSourceReversible($entry);
            LeaseAccounting::assertSourceReversible($entry);
            $bankTransfer = $entry->source_type === 'bank_transfer';
            if ($bankTransfer && $date < $entry->entry_date->toDateString()) {
                throw new DomainException('A transfer correction cannot precede the original transfer date.');
            }
            if ($entry->source_type === 'manual_journal' && $date < $entry->entry_date->toDateString()
                && VatRemittanceReview::where('company_id', $entry->company_id)->where('claimed_journal_id', $entry->id)
                    ->sharedLock()->value('status') === 'confirmed') {
                throw new DomainException('A VAT payment reversal cannot precede the original cash payment date.');
            }
            if (mb_strlen(trim($reason)) < 8 || mb_strlen($reason) > 500) {
                throw new DomainException('Give a reversal reason between 8 and 500 characters.');
            }
            $entry->load('lines');
            $lines = $entry->lines->map(fn ($line) => [
                'account_id' => $line->account_id,
                'debit_minor' => (int) $line->credit_minor,
                'credit_minor' => (int) $line->debit_minor,
                'memo' => $bankTransfer && $line->memo === NativeBankLedger::TRANSFER_PRINCIPAL ? $line->memo : 'Reversal: '.$reason,
            ] + FinancialDimensions::recorded($line))->all();
            $carrying = $bankTransfer ? app(BankCarryingReplay::class)->applyToReversal($entry, $lines) : ['lines' => $lines, 'adjustment_ids' => []];

            $reversal = $this->post(
                $entry->company_id, $date,
                mb_substr('Reversal of '.$entry->entry_no.': '.$reason, 0, 255),
                $carrying['lines'], $bankTransfer ? 'bank_transfer_reversal' : 'journal_reversal', $entry->id, $userId,
                ['reverses' => $entry->entry_no, 'reason' => $reason] + ($carrying['adjustment_ids'] ? ['carrying_adjustment_ids' => $carrying['adjustment_ids']] : []),
                bankMovements: $bankTransfer ? NativeBankLedger::inverseMovements($entry) : [],
            );
            $this->review->complete($approval, $userId, $reversal->id);

            return $reversal;
        });
    }
}

<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\AccountingActionRequest;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\QuickTransaction;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class TransactionCorrectionService
{
    public function __construct(private AccountingActionReview $review) {}

    public function reverse(QuickTransaction $transaction, User $actor, string $date, string $reason, ?int $reviewId = null, ?string $revision = null): JournalEntry
    {
        abort_unless($actor->hasPermission($transaction->company_id, 'transactions.reverse'), 403);

        return DB::transaction(function () use ($transaction, $actor, $date, $reason, $reviewId, $revision) {
            if ($transaction->type === 'expense') {
                AnnualFinancialBudget::lockCompany($transaction->company_id);
            }
            $transaction = QuickTransaction::where('company_id', $transaction->company_id)->lockForUpdate()->findOrFail($transaction->id);
            $company = Company::findOrFail($transaction->company_id);
            $foreign = $transaction->currency !== $company->base_currency;
            if ($foreign) {
                app(PeriodLockService::class)->assertOpen($company->id, $date);
                app(BankCarryingReplay::class)->lockScope($company);
            }
            $approval = $this->review->authorize($transaction, AccountingActionRequest::TRANSACTION_REVERSAL, $actor->id, $date, $reason, $reviewId, $revision);
            if ($transaction->status !== 'posted' || $date < $transaction->transaction_date->toDateString() || $date > $company->localNow()->toDateString()) {
                throw new DomainException('Choose an open correction date from the original transaction date through today.');
            }
            if (mb_strlen(trim($reason)) < 8 || mb_strlen($reason) > 500) {
                throw new DomainException('Explain the correction in 8–500 characters.');
            }
            if (JournalEntry::where('company_id', $company->id)->where('source_type', 'quick_transaction_reversal')->where('source_id', $transaction->id)->exists()) {
                throw new DomainException('This transaction was already reversed. Review its correction history before creating a replacement.');
            }
            $source = JournalEntry::with('lines')->where('company_id', $company->id)->where('source_type', 'quick_transaction')->where('source_id', $transaction->id)->where('status', 'posted')->firstOrFail();
            $lines = $source->lines->map(fn ($line) => ['account_id' => $line->account_id, 'debit_minor' => $line->credit_minor, 'credit_minor' => $line->debit_minor, 'memo' => 'Correction: '.mb_substr($reason, 0, 230)]
                + FinancialDimensions::recorded($line))->all();
            $carrying = $foreign ? app(BankCarryingReplay::class)->applyToReversal($source, $lines) : ['lines' => $lines, 'cash_effect_minor' => 0, 'adjustment_ids' => []];
            $cashEffect = $source->metadata['cash_fx_minor'] ?? $source->lines()
                ->whereHas('account', fn ($account) => $account->where('code', '6900'))
                ->whereIn('memo', NativeBankLedger::REALIZED_MEMOS)->selectRaw('COALESCE(SUM(credit_minor - debit_minor), 0) AS amount')->value('amount');
            $reversal = app(JournalService::class)->post($company->id, $date, 'Reverse '.$transaction->transaction_no, $carrying['lines'], 'quick_transaction_reversal', $transaction->id, $actor->id,
                ['original_journal_id' => $source->id, 'reason' => $reason, 'currency' => $transaction->currency,
                    'exchange_rate' => (string) $transaction->exchange_rate, 'cash_fx_minor' => -SupportedMinor::sum([$cashEffect, $carrying['cash_effect_minor']])]
                    + ($carrying['adjustment_ids'] ? ['carrying_adjustment_ids' => $carrying['adjustment_ids']] : []),
                bankMovements: NativeBankLedger::inverseMovements($source));
            app(AuditService::class)->record('transaction.reversed', $transaction, [], ['reversal_journal_id' => $reversal->id, 'date' => $date, 'reason' => $reason], [], $company->id, $actor->id);
            $this->review->complete($approval, $actor->id, $reversal->id);

            return $reversal;
        });
    }
}

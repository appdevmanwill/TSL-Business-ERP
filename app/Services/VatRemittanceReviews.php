<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\VatRemittanceReview;
use DomainException;
use Illuminate\Support\Facades\DB;

final class VatRemittanceReviews
{
    public function __construct(private MonthlyTaxSchedule $schedule, private AuditService $audit) {}

    public function prepare(Company $company, User $actor, array $data): VatRemittanceReview
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);
        $dates = $this->schedule->dates($company, $data);
        $authority = trim($data['authority']);
        $reference = trim($data['receipt_reference']);
        $receipt = hash('sha256', $company->id.'|'.mb_strtolower($authority).'|'.mb_strtolower($reference));

        return DB::transaction(function () use ($company, $actor, $data, $dates, $authority, $reference, $receipt) {
            $journal = JournalEntry::where('company_id', $company->id)->where('entry_no', $data['journal_number'])->lockForUpdate()->first();
            if (! $journal) {
                throw new DomainException('Choose a posted VAT payment journal from this company.');
            }
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if (VatRemittanceReview::where('company_id', $company->id)->where(fn ($q) => $q
                ->where('claimed_journal_id', $journal->id)->orWhere('receipt_key', $receipt))->lockForUpdate()->first()) {
                throw new DomainException('This journal or authority receipt already has an active VAT remittance record.');
            }
            $payment = $this->payment($company, $journal, $dates['start']);
            if ($payment['amount_minor'] !== Money::fromDecimal($data['receipt_amount'])) {
                throw new DomainException('The receipt amount must equal the posted VAT cash payment.');
            }
            $review = VatRemittanceReview::create($payment + ['company_id' => $company->id, 'journal_entry_id' => $journal->id,
                'claimed_journal_id' => $journal->id, 'receipt_key' => $receipt, 'period_start' => $dates['start'], 'currency' => $company->base_currency,
                'authority' => $authority, 'receipt_reference' => $reference, 'prepared_by' => $actor->id, 'status' => 'pending']);
            $this->audit->record('vat.remittance_evidence_submitted', $review, after: $review->only(['period_start', 'journal_entry_id', 'amount_minor']),
                companyId: $company->id, userId: $actor->id);

            return $review;
        }, 3);
    }

    public function review(Company $company, User $actor, VatRemittanceReview $review, array $data): void
    {
        abort_unless($review->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $review, $data) {
            $journal = JournalEntry::where('company_id', $company->id)->lockForUpdate()->findOrFail($review->journal_entry_id);
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $review = VatRemittanceReview::where('company_id', $company->id)->lockForUpdate()->findOrFail($review->id);
            if ($review->status !== 'pending' || ! $review->prepared_by
                || in_array($actor->id, [$review->prepared_by, $journal->created_by, $journal->posted_by], true)) {
                throw new DomainException('A reviewer independent of the remittance and original journal must decide the pending record.');
            }
            $approved = $data['decision'] === 'confirm';
            if ($approved) {
                $payment = $this->payment($company, $journal, $review->period_start->toDateString());
                if ($payment['amount_minor'] !== $review->amount_minor || $payment['cash_account_id'] !== $review->cash_account_id
                    || $payment['paid_on'] !== $review->paid_on->toDateString() || $review->currency !== $company->base_currency) {
                    throw new DomainException('The original payment or its currency changed. Review the source and prepare the evidence again.');
                }
            }
            $review->update(['status' => $approved ? 'confirmed' : 'declined', 'reviewed_by' => $actor->id,
                'reviewed_at' => now(), 'review_reference' => $data['review_reference'],
                'receipt_key' => $approved ? $review->receipt_key : null, 'claimed_journal_id' => $approved ? $journal->id : null]);
            $this->audit->record('vat.remittance_evidence_reviewed', $review, after: ['status' => $review->status, 'journal_entry_id' => $journal->id],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function payment(Company $company, JournalEntry $journal, string $period): array
    {
        $date = $journal->entry_date->toDateString();
        if ($journal->status !== 'posted' || $journal->source_type !== 'manual_journal' || $journal->reverses_entry_id !== null
            || $date < $period || $date > $company->localNow()->toDateString()
            || $journal->reversal()->where('company_id', $company->id)->where('status', 'posted')->lockForUpdate()->first(['id'])) {
            throw new DomainException('Use an unreversed, posted VAT payment journal dated from the selected month through today.');
        }
        $vat = $this->schedule->vatControls($company->id)->where('type', 'liability')->pluck('id')->map(intval(...))->all();
        $cash = null;
        $debit = 0;
        foreach ($journal->lines()->with('account')->lockForUpdate()->get() as $line) {
            $account = $line->account;
            if (! $account || $account->company_id !== $company->id) {
                throw new DomainException('The journal account evidence does not belong to this company.');
            }
            if ($line->credit_minor === 0 && $line->debit_minor > 0 && in_array($account->id, $vat, true)) {
                $debit = SupportedMinor::sum([$debit, $line->debit_minor]);
            } elseif (! $cash && $account->type === 'asset' && in_array($account->subtype, ['cash', 'bank'], true)
                && $line->debit_minor === 0 && $line->credit_minor > 0
                && (! $line->native_currency || $line->native_currency === $company->base_currency)
                && ! BankAccount::forLedger($company->id, $account->id)->where('currency', '<>', $company->base_currency)->exists()) {
                $cash = $line;
            } else {
                throw new DomainException('Use a journal with VAT payable debits and one functional-currency cash or bank credit.');
            }
        }
        if (! $cash || $debit <= 0 || $cash->credit_minor !== $debit) {
            throw new DomainException('The posted VAT portions must equal the cash payment.');
        }

        return ['cash_account_id' => $cash->account_id, 'amount_minor' => $debit, 'paid_on' => $date];
    }
}

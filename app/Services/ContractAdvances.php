<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\ContractAdvanceReview;
use App\Models\ContractMovement;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\ServiceContract;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ContractAdvances
{
    public const SOURCE = 'contract_advance';

    public const KINDS = ['assign' => 'Assign receipt to contract', 'apply' => 'Apply assigned advance to invoice',
        'settle' => 'Apply unassigned receipt to posted invoice', 'release' => 'Return assigned advance to Customer Deposits',
        'reverse' => 'Undo an invoice application'];

    public function __construct(private ContractAccounting $accounting, private PeriodLockService $periods, private AuditService $audit) {}

    public function canPrepare(Company $company, User $actor): bool
    {
        return $this->accounting->canPrepare($company, $actor) && $actor->hasPermission($company->id, 'payments.view');
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $this->accounting->canReview($company, $actor) && $actor->hasPermission($company->id, 'payments.post');
    }

    public function reviews(ServiceContract $contract): Builder
    {
        return ContractAdvanceReview::where('company_id', $contract->company_id)->where('service_contract_id', $contract->id);
    }

    public function prepare(Company $company, ServiceContract $contract, User $actor, array $input): void
    {
        abort_unless($this->canPrepare($company, $actor), 403);
        DB::transaction(function () use ($company, $contract, $actor, $input) {
            $kind = $input['kind'];
            $parent = isset($input['parent_id']) ? $this->reviews($contract)->findOrFail($input['parent_id']) : null;
            $date = $input['posting_on'];
            $invoice = $this->lockInvoice($company, $kind === 'reverse' ? $parent?->invoice_id : ($input['invoice_id'] ?? null));
            $this->periods->assertOpen($company->id, $date);
            $contract = $this->lockContract($company, $contract, $date);
            $payment = $this->receipt($company, $contract, $parent?->payment_id ?? $input['payment_id'], $date);
            $amount = Money::fromDecimal($input['amount']);
            $beforeBilling = $kind === 'apply' && $invoice && ! in_array($invoice->status, ['posted', 'paid'], true);
            $record = new ContractAdvanceReview(['company_id' => $company->id, 'service_contract_id' => $contract->id,
                'payment_id' => $payment->id, 'parent_id' => $parent?->id, 'invoice_id' => $invoice?->id, 'kind' => $kind, 'status' => 'pending',
                'amount_minor' => $amount, 'posting_on' => $date, 'before_billing' => $beforeBilling,
                'invoice_fingerprint' => $invoice ? $this->invoiceFingerprint($invoice) : null, 'prepared_by' => $actor->id,
                'reference' => $input['reference'], 'reason' => $input['reason']]);
            $this->assertEligible($company, $contract, $payment, $record, $invoice);
            $record->save();
            $this->record($record, $actor->id);
        }, 3);
    }

    public function review(Company $company, ServiceContract $contract, User $actor, int $id, string $decision, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $contract, $actor, $id, $decision, $note) {
            $row = $this->reviews($contract)->findOrFail($id);
            $date = $row->posting_on->toDateString();
            $invoice = $decision === 'approve' ? $this->lockInvoice($company, $row->invoice_id) : null;
            if ($decision === 'approve') {
                $this->periods->assertOpen($company->id, $date);
                $contract = $this->lockContract($company, $contract, $date);
                $payment = $this->receipt($company, $contract, $row->payment_id, $date);
            }
            $row = $this->reviews($contract)->lockForUpdate()->findOrFail($id);
            if ($decision === 'cancel') {
                if ($row->status !== 'reserved') {
                    throw new DomainException('Only an unused invoice reservation can be cancelled.');
                }
                $row->update(['status' => 'cancelled']);
                $this->record($row, $actor->id, $note);

                return;
            }
            abort_if(! $row->prepared_by || $row->prepared_by === $actor->id, 403, 'A different Finance user must review this advance.');
            if ($row->status !== 'pending') {
                throw new DomainException('This advance already has a decision.');
            }
            $row->fill(['reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            if ($decision === 'approve') {
                $this->assertEligible($company, $contract, $payment, $row, $invoice);
                if (! $row->before_billing) {
                    $this->post($company, $contract, $row, $invoice, $actor->id);

                    return;
                }
            }
            $row->update(['status' => $decision === 'approve' ? 'reserved' : 'declined']);
            $this->record($row, $actor->id);
        }, 3);
    }

    public function reserved(BusinessDocument $invoice, ServiceContract $contract): Collection
    {
        $reserved = ContractAdvanceReview::where('company_id', $contract->company_id)->where('invoice_id', $invoice->id)
            ->where('status', 'reserved')->orderBy('id')->lockForUpdate()->get();
        if ($reserved->contains(fn ($row) => $row->service_contract_id !== $contract->id || ! $this->sameInvoice($row, $invoice))
            || SupportedMinor::sum($reserved->pluck('amount_minor')) > $invoice->subtotal_minor) {
            throw new DomainException('The approved advance reservation no longer matches this invoice. Cancel it and prepare a fresh request.');
        }

        return $reserved;
    }

    public function postReserved(BusinessDocument $invoice, ContractMovement $billing): void
    {
        $contract = ServiceContract::whereKey($billing->service_contract_id)->lockForUpdate()->firstOrFail();
        $rows = $this->reserved($invoice, $contract);
        if ($rows->isEmpty()) {
            return;
        }
        $company = Company::findOrFail($contract->company_id);
        foreach ($rows as $row) {
            $this->post($company, $contract, $row, $invoice, $invoice->posted_by ?? $row->reviewed_by);
        }
    }

    public function assertNoReservation(BusinessDocument $invoice): void
    {
        if (ContractAdvanceReview::where('company_id', $invoice->company_id)->where('invoice_id', $invoice->id)
            ->where('status', 'reserved')->lockForUpdate()->first(['id'])) {
            throw new DomainException('Resolve the approved contract advance reservation before changing the agreement on this invoice.');
        }
    }

    private function post(Company $company, ServiceContract $contract, ContractAdvanceReview $row, ?BusinessDocument $invoice, int $actor): void
    {
        $date = $row->posting_on->toDateString();
        $advance = self::advanceChange($row);
        $movement = $advance !== 0 ? $contract->movements()->create($this->accounting->deltas($contract, -$advance) + [
            'kind' => 'advance', 'status' => 'pending', 'advance_review_id' => $row->id, 'amount_minor' => $advance,
            'posting_on' => $date, 'prepared_by' => $row->prepared_by, 'reviewed_by' => $row->reviewed_by,
        ]) : null;
        $lines = $this->journalLines($company->id, $row, $movement);
        $journal = app(JournalService::class)->post($company->id, $date, self::KINDS[$row->kind].' · '.$row->reference,
            $lines, self::SOURCE, $row->id, $actor);
        if ($movement) {
            $movement->update(['status' => 'posted', 'journal_entry_id' => $journal->id, 'reviewed_at' => now()]);
            $contract->update(['advance_minor' => SupportedMinor::sum([$contract->advance_minor, $advance]), 'last_posted_on' => $date]);
        }
        if ($invoice) {
            $applied = $row->kind === 'reverse' ? -$row->amount_minor : $row->amount_minor;
            $remaining = SupportedMinor::difference($invoice->balance_minor, $applied);
            $totalApplied = SupportedMinor::sum([$invoice->metadata['contract_advance_applied_minor'] ?? 0, $applied]);
            if ($remaining < 0 || $remaining > $invoice->total_minor || $totalApplied < 0 || $totalApplied > $invoice->subtotal_minor) {
                throw new DomainException('The advance exceeds the current invoice balance or its original amount.');
            }
            $invoice->update(['balance_minor' => $remaining, 'status' => $remaining === 0 ? 'paid' : 'posted',
                'metadata' => array_replace($invoice->metadata ?? [], ['base_balance_minor' => $remaining, 'contract_advance_applied_minor' => $totalApplied])]);
        }
        $row->update(['status' => 'posted', 'journal_entry_id' => $journal->id]);
        $this->record($row, $actor);
    }

    public static function advanceChange(ContractAdvanceReview $row): int
    {
        return match ($row->kind) {
            'assign' => $row->amount_minor,
            'apply', 'release' => -$row->amount_minor,
            default => 0,
        };
    }

    private function assertEligible(Company $company, ServiceContract $contract, Payment $payment, ContractAdvanceReview $row, ?BusinessDocument $invoice): void
    {
        $amount = $row->amount_minor;
        $date = $row->posting_on->toDateString();
        if ($amount <= 0) {
            throw new DomainException('Enter a positive amount.');
        }
        if ($row->parent_id) {
            $parent = $this->reviews($contract)->where('status', 'posted')->where('payment_id', $payment->id)->lockForUpdate()->findOrFail($row->parent_id);
            $correctParent = $row->kind === 'reverse' ? in_array($parent->kind, ['apply', 'settle'], true) : $parent->kind === 'assign';
            if (! $correctParent || $date < $parent->posting_on->toDateString() || $amount > $this->remaining($parent, $row->id, lock: true)) {
                throw new DomainException('Choose an eligible earlier advance with enough unclaimed balance.');
            }
        } elseif ($amount > $this->unused($payment, $row->id, lock: true)) {
            throw new DomainException('The receipt does not have that amount of unassigned customer deposits left.');
        } elseif (ContractAdvanceReview::where('company_id', $company->id)->where('payment_id', $payment->id)
            ->where('status', 'posted')->whereIn('kind', ['assign', 'settle', 'release', 'reverse'])
            ->where('posting_on', '>', $date)->lockForUpdate()->first(['id'])) {
            throw new DomainException('Use a date on or after the latest posted assignment or correction for this receipt.');
        }
        if ($row->kind === 'assign' && SupportedMinor::sum([$contract->billed_minor, $contract->advance_minor, $amount]) > $contract->price_minor) {
            throw new DomainException('Billing and assigned advances would exceed the agreed net consideration. Apply the receipt to an existing invoice if appropriate.');
        }
        if (! $invoice) {
            return;
        }
        $posted = in_array($invoice->status, ['posted', 'paid'], true);
        $linked = $posted ? $contract->movements()->where('business_document_id', $invoice->id)->where('kind', 'invoice')->where('status', 'posted')->exists()
            : $invoice->service_contract_id === $contract->id;
        if (! $linked || $invoice->type !== 'invoice' || $invoice->contact_id !== $contract->customer_id || $invoice->currency !== $company->base_currency
            || $invoice->exchange_rate !== '1.00000000' || ! $this->sameInvoice($row, $invoice) || $date < $invoice->issue_date->toDateString()
            || $row->before_billing === $posted || (! $posted && (! in_array($invoice->status, ['draft', 'approved'], true) || $date !== $invoice->issue_date->toDateString()))) {
            throw new DomainException('Choose an invoice for this agreement with matching customer, date and financial terms.');
        }
        $other = ContractAdvanceReview::where('company_id', $company->id)->where('invoice_id', $invoice->id)
            ->whereIn('kind', ['apply', 'settle'])->whereIn('status', ['pending', 'reserved', 'posted'])
            ->when($row->id, fn ($query) => $query->whereKeyNot($row->id))->lockForUpdate()->get(['status', 'amount_minor']);
        $reversed = ContractAdvanceReview::where('company_id', $company->id)->where('invoice_id', $invoice->id)
            ->where('kind', 'reverse')->where('status', 'posted')->lockForUpdate()->pluck('amount_minor');
        $netLimit = SupportedMinor::sum([$invoice->subtotal_minor, -SupportedMinor::sum($other->pluck('amount_minor')), SupportedMinor::sum($reversed)]);
        if ($row->kind === 'reverse' ? $amount > $invoice->total_minor - $invoice->balance_minor
            : ($amount > $netLimit || ($posted && $amount > $invoice->balance_minor - SupportedMinor::sum($other->where('status', '!=', 'posted')->pluck('amount_minor'))))) {
            throw new DomainException('The allocation must fit the available net consideration and the current invoice balance.');
        }
    }

    public function unused(Payment $receipt, ?int $exclude = null, bool $lock = false): int
    {
        $rows = ContractAdvanceReview::where('company_id', $receipt->company_id)->where('payment_id', $receipt->id)
            ->where(fn ($query) => $query->whereIn('kind', ['assign', 'settle'])->whereIn('status', ['pending', 'posted'])
                ->orWhere(fn ($restore) => $restore->whereIn('kind', ['release', 'reverse'])->where('status', 'posted')))
            ->when($exclude, fn ($query) => $query->whereKeyNot($exclude))->when($lock, fn ($query) => $query->lockForUpdate())->get(['kind', 'amount_minor']);

        return SupportedMinor::sum([$receipt->unallocated_minor, ...$rows->map(fn ($row) => in_array($row->kind, ['release', 'reverse'], true)
            ? $row->amount_minor : -$row->amount_minor)->all()]);
    }

    public function remaining(ContractAdvanceReview $parent, ?int $exclude = null, bool $lock = false): int
    {
        $used = ContractAdvanceReview::where('company_id', $parent->company_id)->where('parent_id', $parent->id)
            ->whereIn('status', ['pending', 'reserved', 'posted'])->when($exclude, fn ($query) => $query->whereKeyNot($exclude))
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('amount_minor');

        return SupportedMinor::difference($parent->amount_minor, SupportedMinor::sum($used));
    }

    private function receipt(Company $company, ServiceContract $contract, int $id, string $date): Payment
    {
        $row = Payment::where('company_id', $company->id)->lockForUpdate()->findOrFail($id);
        if ($row->direction !== 'receipt' || $row->status !== 'posted' || $row->contact_id !== $contract->customer_id
            || $row->currency !== $company->base_currency || $row->exchange_rate !== '1.00000000' || $row->unallocated_minor <= 0
            || $row->payment_date->toDateString() > $date) {
            throw new DomainException('Choose a posted company-currency receipt with an unallocated amount for this customer.');
        }
        $account = $this->account($company->id, '2200');
        $journal = JournalEntry::where('company_id', $company->id)->where('source_type', 'payment')->where('source_id', $row->id)->where('status', 'posted')->firstOrFail();
        $recorded = $journal->lines()->where('account_id', $account)->where('debit_minor', 0)->pluck('credit_minor');
        if (SupportedMinor::sum($recorded) !== (int) $row->unallocated_minor) {
            throw new DomainException('The original Customer Deposits journal and receipt disagree.');
        }

        return $row;
    }

    private function lockInvoice(Company $company, ?int $id): ?BusinessDocument
    {
        return $id ? BusinessDocument::where('company_id', $company->id)->lockForUpdate()->findOrFail($id) : null;
    }

    private function lockContract(Company $company, ServiceContract $contract, string $date): ServiceContract
    {
        $contract = ServiceContract::where('company_id', $company->id)->where('status', 'active')->lockForUpdate()->findOrFail($contract->id);
        if ($date > $company->localNow()->toDateString() || $date < $contract->agreed_on->toDateString()
            || ($contract->last_posted_on && $date < $contract->last_posted_on->toDateString())) {
            throw new DomainException('Use an open date from the agreement and last contract movement through today.');
        }

        return $contract;
    }

    private function invoiceFingerprint(BusinessDocument $invoice): string
    {
        return hash('sha256', json_encode([$invoice->id, $invoice->project_id, $invoice->service_contract_id, $invoice->contact_id,
            $invoice->currency, $invoice->exchange_rate, $invoice->issue_date->toDateString(), $invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor], JSON_THROW_ON_ERROR));
    }

    private function sameInvoice(ContractAdvanceReview $row, BusinessDocument $invoice): bool
    {
        return hash_equals($row->invoice_fingerprint ?? '', $this->invoiceFingerprint($invoice));
    }

    public function assertJournal(int $company, array $actual, ?int $id, string $date): void
    {
        $row = ContractAdvanceReview::where('company_id', $company)->whereIn('status', ['pending', 'reserved'])->where('posting_on', $date)->sharedLock()->find($id);
        $movement = $this->pendingMovement($id);
        $keys = array_flip(['account_id', 'debit_minor', 'credit_minor']);
        if (! $row || (self::advanceChange($row) !== 0) !== ($movement !== null)
            || $this->journalLines($company, $row, $movement) !== array_map(fn ($line) => array_intersect_key($line, $keys), $actual)) {
            throw new DomainException('Post customer advances through the approved contract advance workflow.');
        }
    }

    public function pendingMovement(?int $id): ?ContractMovement
    {
        return ContractMovement::where('advance_review_id', $id)->where('kind', 'advance')->where('status', 'pending')->sharedLock()->first();
    }

    private function journalLines(int $company, ContractAdvanceReview $row, ?ContractMovement $movement): array
    {
        $amount = $row->amount_minor;
        $lines = $movement ? $this->accounting->controls($movement, $this->accounting->policy($company, lock: true)) : [];
        if (in_array($row->kind, ['assign', 'settle', 'release', 'reverse'], true)) {
            $debit = in_array($row->kind, ['assign', 'settle'], true);
            $lines[] = ['account_id' => $this->account($company, '2200'), 'debit_minor' => $debit ? $amount : 0, 'credit_minor' => $debit ? 0 : $amount];
        }
        if ($row->invoice_id) {
            $debit = $row->kind === 'reverse';
            $lines[] = ['account_id' => $this->account($company, '1100'), 'debit_minor' => $debit ? $amount : 0, 'credit_minor' => $debit ? 0 : $amount];
        }

        return $lines;
    }

    private function account(int $company, string $code): int
    {
        return Account::where('company_id', $company)->where('code', $code)->where('active', true)->firstOrFail(['id'])->id;
    }

    private function record(ContractAdvanceReview $row, int $actor, ?string $reason = null): void
    {
        $this->audit->record('contract.advance_'.$row->status, $row, after: $row->only(['kind', 'status', 'amount_minor', 'payment_id', 'parent_id',
            'invoice_id', 'journal_entry_id', 'reference']), meta: $reason ? ['reason' => $reason] : [], companyId: $row->company_id, userId: $actor);
    }
}

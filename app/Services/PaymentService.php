<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\User;
use App\Models\WithholdingEntry;
use DomainException;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(
        private SequenceService $seq,
        private JournalService $journals,
        private FinanceReviewSettings $settings,
        private PeriodLockService $periods,
        private AuditService $audit,
        private WithholdingTax $withholding,
    ) {}

    public function requiresReview(int $companyId, bool $lock = false): bool
    {
        return $this->settings->enabled($companyId, FinanceReviewSettings::PAYMENTS, $lock);
    }

    public function canPrepare(User $actor, int $companyId, bool $invoice = false): bool
    {
        return $actor->hasPermission($companyId, 'payments.prepare')
            && $actor->hasPermission($companyId, $invoice ? 'documents.view' : 'payments.view');
    }

    public function canReview(User $actor, int $companyId): bool
    {
        return $actor->hasPermission($companyId, 'payments.view') && $actor->hasPermission($companyId, 'payments.post');
    }

    public function post(int $companyId, array $data, ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($companyId, $data, $userId) {
            $plan = $this->plan($companyId, $data);
            if ($plan['withholding'] || $this->requiresReview($companyId, lock: true)) {
                throw new DomainException('Send this payment for independent review before posting.');
            }

            return $this->postPlan($plan, $userId, $userId);
        });
    }

    public function prepare(int $companyId, array $data, User $actor, ?int $invoiceId = null): PaymentReview
    {
        abort_unless($this->canPrepare($actor, $companyId, $invoiceId !== null), 403);

        return DB::transaction(function () use ($companyId, $data, $actor, $invoiceId) {
            $plan = $this->plan($companyId, $data);
            $intent = $plan['snapshot']['intent'];
            if ($invoiceId !== null && ($intent['direction'] !== 'receipt' || array_column($intent['allocations'], 'document_id') !== [$invoiceId])) {
                throw new DomainException('An invoice receipt request must be allocated to the originating invoice.');
            }
            $this->periods->assertOpen($companyId, $intent['payment_date']);
            $review = PaymentReview::create([
                'company_id' => $companyId, 'prepared_by' => $actor->id, 'source_invoice_id' => $invoiceId,
                'intent' => $intent, 'snapshot' => $plan['snapshot'], 'status' => 'pending',
                'review_sha256' => $this->snapshotHash($plan['snapshot']),
            ]);
            $this->audit->record('payment.review_requested', $review, [], [
                'amount_minor' => $intent['amount_minor'], 'currency' => $intent['currency'],
                'source_invoice_id' => $invoiceId, 'revision' => $review->revision(),
            ], [], $companyId, $actor->id);

            return $review;
        });
    }

    public function approve(PaymentReview $review, User $actor, string $revision): Payment
    {
        return DB::transaction(function () use ($review, $actor, $revision) {
            $review = PaymentReview::where('company_id', $review->company_id)->lockForUpdate()->findOrFail($review->id);
            abort_unless($this->canReview($actor, $review->company_id) && (int) $review->prepared_by !== $actor->id, 403);
            $this->assertPendingRevision($review, $revision);
            $preparer = User::find($review->prepared_by);
            if (! $preparer || ! $this->canPrepare($preparer, $review->company_id, $review->source_invoice_id !== null)) {
                throw new DomainException('The preparer no longer has access. Decline this request and ask an authorised colleague to submit a new one.');
            }
            $plan = $this->plan($review->company_id, $review->intent);
            if (! hash_equals($review->review_sha256, $this->snapshotHash($plan['snapshot']))) {
                throw new DomainException('The reviewed balances or posting details changed. Decline this request and prepare a fresh one.');
            }
            $payment = $this->postPlan($plan, $review->prepared_by, $actor->id);
            $this->resolve($review, 'posted', $actor, payment: $payment);
            if ($review->source_invoice_id) {
                $invoice = $payment->allocations->sole()->document;
                $this->audit->record('document.payment_recorded', $invoice, [], [
                    'payment_id' => $payment->id, 'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
                    'payment_review_id' => $review->id,
                ], [], $review->company_id, $actor->id);
            }

            return $payment;
        });
    }

    public function decline(PaymentReview $review, User $actor, string $revision, string $reason): void
    {
        DB::transaction(function () use ($review, $actor, $revision, $reason) {
            $review = PaymentReview::where('company_id', $review->company_id)->lockForUpdate()->findOrFail($review->id);
            $own = (int) $review->prepared_by === $actor->id;
            abort_unless(($own && $this->canPrepare($actor, $review->company_id, $review->source_invoice_id !== null))
                || (! $own && $this->canReview($actor, $review->company_id)), 403);
            $this->assertPendingRevision($review, $revision);
            $this->resolve($review, $own ? 'withdrawn' : 'declined', $actor, $reason);
        });
    }

    private function assertPendingRevision(PaymentReview $review, string $revision): void
    {
        if ($review->status !== 'pending' || ! hash_equals($review->revision(), $revision)) {
            throw new DomainException('This review changed or was already resolved. Reload before continuing.');
        }
    }

    private function resolve(PaymentReview $review, string $status, User $actor, ?string $reason = null, ?Payment $payment = null): void
    {
        $review->update(['status' => $status, 'resolved_by' => $actor->id, 'resolved_at' => now(),
            'resolution_note' => $reason, 'payment_id' => $payment?->id]);
        $this->audit->record('payment.review_'.$status, $review, ['status' => 'pending'], [
            'status' => $status, 'prepared_by' => $review->prepared_by, 'payment_id' => $payment?->id,
            'revision' => $review->revision(), 'reason' => $reason,
        ], [], $review->company_id, $actor->id);
    }

    private function plan(int $companyId, array $data): array
    {
        $company = Company::findOrFail($companyId);
        if (! in_array($data['currency'], app(DocumentSettingsService::class)->enabledCurrencies($companyId), true)) {
            throw new DomainException('Enable this currency in Currency & Exchange Rates before creating a new transaction.');
        }
        Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['exchange_rate'] ?? '1');
        $this->positiveMinor($data['amount_minor'] ?? null);
        if (! in_array($data['direction'] ?? '', ['receipt', 'payment'], true)) {
            throw new DomainException('Choose receipt or payment.');
        }
        $contact = ! empty($data['contact_id']) ? Contact::where('company_id', $companyId)->findOrFail($data['contact_id']) : null;
        $cash = Account::where('company_id', $companyId)->where('active', true)->findOrFail($data['cash_account_id']);
        if ($cash->type !== 'asset' || ! in_array($cash->subtype, ['cash', 'bank'], true)) {
            throw new DomainException('Payment requires an active cash or bank asset account.');
        }
        $allocations = $data['allocations'] ?? [];
        if (! is_array($allocations)) {
            throw new DomainException('Allocations must be a list.');
        }
        $seen = [];
        $allocatedMinor = 0;
        foreach ($allocations as $allocation) {
            if (! is_array($allocation) || ! isset($allocation['document_id']) || isset($seen[$allocation['document_id']])) {
                throw new DomainException('Allocate to each document at most once per payment.');
            }
            $seen[$allocation['document_id']] = true;
            $this->positiveMinor($allocation['document_amount_minor'] ?? null);
            $this->positiveMinor($allocation['payment_amount_minor'] ?? null);
            $allocatedMinor += $allocation['payment_amount_minor'];
            if ($allocatedMinor > $data['amount_minor']) {
                throw new DomainException('Allocations exceed payment.');
            }
        }
        // Lock documents in stable order before changing any balances.
        $documents = BusinessDocument::where('company_id', $companyId)->whereIn('id', array_keys($seen))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($documents->count() !== count($seen)) {
            throw new DomainException('A selected document is unavailable in this company.');
        }
        $payment = new Payment([
            'company_id' => $companyId,
            // Validated HTML select values remain strings; compare normalized foreign IDs.
            'contact_id' => isset($data['contact_id']) ? (int) $data['contact_id'] : null,
            'direction' => $data['direction'],
            'payment_date' => $data['payment_date'],
            'currency' => $data['currency'],
            'exchange_rate' => $data['exchange_rate'] ?? '1',
            'amount_minor' => $data['amount_minor'],
            'unallocated_minor' => $data['amount_minor'] - $allocatedMinor,
            'cash_account_id' => $cash->id,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'status' => 'draft',
        ]);
        $basePayment = Money::baseAmount($payment->amount_minor, $payment->exchange_rate);
        if ($basePayment <= 0) {
            throw new DomainException('Payment rounds to zero in the functional currency.');
        }
        $baseControl = $fx = $cumulativePaymentMinor = $baseSettled = 0;
        $settlements = [];
        $withholdingLines = [];
        foreach ($allocations as $allocation) {
            $document = $documents->get($allocation['document_id']);
            if ($document->status !== 'posted' || $document->balance_minor <= 0) {
                throw new DomainException('Allocate only to posted documents with an outstanding balance.');
            }
            if ($payment->contact_id !== null && $document->contact_id !== $payment->contact_id) {
                throw new DomainException('Payment contact does not match document contact.');
            }
            $requiredType = $payment->direction === 'receipt' ? 'invoice' : 'bill';
            if ($document->type !== $requiredType) {
                throw new DomainException('Payment direction does not match the document type.');
            }
            if ($payment->payment_date->lt($document->issue_date)) {
                throw new DomainException('Payment cannot precede its allocated document.');
            }
            $documentMinor = $allocation['document_amount_minor'];
            $paymentMinor = $allocation['payment_amount_minor'];
            if ($documentMinor > $document->balance_minor) {
                throw new DomainException('Allocation exceeds the outstanding document balance.');
            }
            $withholdingInput = $allocation['withholding'] ?? null;
            $withholding = null;
            if ($withholdingInput !== null) {
                if (! is_array($withholdingInput)) {
                    throw new DomainException('Enter the withholding rule, basis and evidence for this allocation.');
                }
                // MySQL JSON may return nested object keys in a different order.
                // Rebuild the reviewed input before hashing the posting intent.
                $withholdingInput = [
                    'rule_id' => (int) ($withholdingInput['rule_id'] ?? 0),
                    'basis_minor' => SupportedMinor::amount($withholdingInput['basis_minor'] ?? 0),
                    'evidence_reference' => $withholdingInput['evidence_reference'] ?? '',
                    'exchange_rate' => $withholdingInput['exchange_rate'] ?? null,
                ];
                $withholding = $this->withholding->allocation($company, $payment, $document, $withholdingInput, $documentMinor);
            }
            if ($document->currency === $payment->currency && $documentMinor !== $paymentMinor + ($withholding['amount_minor'] ?? 0)) {
                throw new DomainException('Amounts in the same currency must match; discounts and writeoffs need an explicit correction.');
            }
            $metadata = $document->metadata ?? [];
            $baseOutstanding = (int) ($metadata['base_balance_minor'] ??
                ((int) ($metadata['base_total_minor'] ?? Money::baseAmount($document->total_minor, $document->exchange_rate))
                    - (int) $document->allocations()->sum('base_allocated_minor')));
            if ($baseOutstanding < 0) {
                throw new DomainException('Document carrying value is inconsistent; review previous settlements.');
            }
            $documentBase = Money::proportion($baseOutstanding, $documentMinor, (int) $document->balance_minor);
            $cumulativePaymentMinor += $paymentMinor;
            $cumulativeBase = Money::proportion($basePayment, $cumulativePaymentMinor, (int) $payment->amount_minor);
            $settlementBase = $cumulativeBase - $baseSettled;
            $baseSettled = $cumulativeBase;
            $lineFx = SupportedMinor::sum([$settlementBase, $withholding['base_amount_minor'] ?? 0, -$documentBase]);
            $record = [
                'business_document_id' => $document->id,
                'document_amount_minor' => $documentMinor,
                'payment_amount_minor' => $paymentMinor,
                'base_allocated_minor' => $documentBase,
                'fx_gain_loss_minor' => $lineFx,
            ];
            if ($withholding) {
                $record['withholding_minor'] = $withholding['amount_minor'];
                $withholdingLines[$withholding['account_id']] = SupportedMinor::sum([
                    $withholdingLines[$withholding['account_id']] ?? 0, $withholding['base_amount_minor'],
                ]);
            }
            $remaining = (int) $document->balance_minor - $documentMinor;
            $after = [
                'balance_minor' => $remaining,
                'status' => $remaining === 0 ? 'paid' : 'posted',
                'metadata' => array_merge($metadata, ['base_balance_minor' => $baseOutstanding - $documentBase]),
            ];
            $settlements[] = [
                'document' => $document, 'record' => $record, 'after' => $after,
                'withholding' => $withholding,
                'withholding_input' => $withholdingInput,
                'snapshot' => $record + ['document_no' => $document->number, 'currency' => $document->currency,
                    'balance_minor' => (int) $document->balance_minor, 'base_balance_minor' => $baseOutstanding]
                    + ($withholding ? ['withholding' => $withholding] : []),
            ];
            $baseControl += $documentBase;
            $fx += $lineFx;
        }
        $account = fn (string $code) => Account::where('company_id', $companyId)->where('active', true)->where('code', $code)->firstOrFail();
        $receipt = $payment->direction === 'receipt';
        $lines = [['account_id' => $cash->id, 'debit_minor' => $receipt ? $basePayment : 0, 'credit_minor' => $receipt ? 0 : $basePayment]];
        if ($baseControl > 0) {
            $lines[] = ['account_id' => $account($receipt ? '1100' : '2000')->id, 'debit_minor' => $receipt ? 0 : $baseControl, 'credit_minor' => $receipt ? $baseControl : 0, 'memo' => $receipt ? 'AR settlement' : 'AP settlement'];
        }
        foreach ($withholdingLines as $accountId => $balance) {
            $lines[] = ['account_id' => $accountId, 'debit_minor' => $receipt ? $balance : 0, 'credit_minor' => $receipt ? 0 : $balance,
                'memo' => $receipt ? 'Customer withholding tax credit' : 'Supplier withholding tax payable'];
        }
        $unallocatedBase = $basePayment - $baseSettled;
        if ($unallocatedBase > 0) {
            $lines[] = ['account_id' => $account($receipt ? '2200' : '1250')->id, 'debit_minor' => $receipt ? 0 : $unallocatedBase, 'credit_minor' => $receipt ? $unallocatedBase : 0, 'memo' => $receipt ? 'Customer deposit' : 'Supplier advance'];
        }
        if ($fx !== 0) {
            $debitFx = ($receipt && $fx < 0) || (! $receipt && $fx > 0);
            $lines[] = ['account_id' => $account('6900')->id, 'debit_minor' => $debitFx ? abs($fx) : 0, 'credit_minor' => $debitFx ? 0 : abs($fx), 'memo' => $debitFx ? 'Realized FX loss' : 'Realized FX gain'];
        }
        $movements = [$cash->id => ['currency' => $payment->currency, 'amount_minor' => $receipt ? $payment->amount_minor : -$payment->amount_minor]];
        $bookedLines = app(NativeBankLedger::class)->project($companyId, $payment->payment_date->toDateString(), $lines, $movements);
        $intent = $payment->only(['direction', 'contact_id', 'currency', 'exchange_rate', 'amount_minor', 'cash_account_id', 'reference', 'notes']);
        $intent['payment_date'] = $payment->payment_date->toDateString();
        $intent['allocations'] = array_map(fn ($settlement) => [
            'document_id' => (int) $settlement['record']['business_document_id'],
            'document_amount_minor' => $settlement['record']['document_amount_minor'],
            'payment_amount_minor' => $settlement['record']['payment_amount_minor'],
        ] + ($settlement['withholding_input'] === null ? [] : ['withholding' => $settlement['withholding_input']]), $settlements);
        $ledgerAccounts = Account::where('company_id', $companyId)->whereIn('id', array_column($bookedLines, 'account_id'))
            ->get(['id', 'code', 'name'])->keyBy('id');
        $snapshot = [
            'intent' => $intent, 'cash_account' => $cash->code.' '.$cash->name, 'contact' => $contact?->name,
            'base_currency' => $company->base_currency, 'base_payment_minor' => $basePayment,
            'unallocated_minor' => $payment->unallocated_minor, 'base_unallocated_minor' => $unallocatedBase,
            'allocations' => array_column($settlements, 'snapshot'),
            'ledger' => array_map(function ($line) use ($ledgerAccounts) {
                $account = $ledgerAccounts->get($line['account_id']);

                return $line + ['account' => $account->code.' '.$account->name];
            }, $bookedLines),
        ];

        return ['payment' => $payment, 'settlements' => $settlements, 'lines' => $lines, 'snapshot' => $snapshot, 'withholding' => $withholdingLines !== [],
            'movements' => $movements, 'booked_amounts' => NativeBankLedger::bookedAmounts($bookedLines)];
    }

    private function postPlan(array $plan, ?int $preparedBy, ?int $postedBy): Payment
    {
        $payment = $plan['payment'];
        $payment->payment_no = $this->seq->next($payment->company_id, 'payment:'.$payment->direction, $payment->direction === 'receipt' ? 'RCT-' : 'PAY-');
        $payment->created_by = $preparedBy;
        $payment->save();
        foreach ($plan['settlements'] as $settlement) {
            $allocation = $payment->allocations()->create($settlement['record']);
            if ($settlement['withholding']) {
                $entry = WithholdingEntry::create($settlement['withholding'] + [
                    'company_id' => $payment->company_id, 'payment_allocation_id' => $allocation->id,
                ]);
                $this->audit->record('tax.withholding.recorded', $entry, after: $entry->only([
                    'direction', 'currency', 'amount_minor', 'base_amount_minor', 'withholding_rule_id',
                ]), companyId: $payment->company_id, userId: $postedBy);
            }
            $settlement['document']->update($settlement['after']);
        }
        $lines = $plan['lines'];
        $lines[0]['memo'] = $payment->payment_no;
        $this->journals->post($payment->company_id, $payment->payment_date->toDateString(), 'Payment '.$payment->payment_no, $lines, 'payment', $payment->id, $postedBy,
            ['currency' => $payment->currency, 'exchange_rate' => (string) $payment->exchange_rate],
            bankMovements: $plan['movements'], expectedBankLines: $plan['booked_amounts']);
        $payment->update(['status' => 'posted', 'posted_by' => $postedBy, 'posted_at' => now()]);
        $this->audit->record('payment.posted', $payment, [], ['payment_no' => $payment->payment_no, 'direction' => $payment->direction], [], $payment->company_id, $postedBy);
        app(IntegrationWebhooks::class)->paymentPosted($payment);

        return $payment->load('allocations.document');
    }

    private function snapshotHash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function positiveMinor(mixed $value): void
    {
        if (! is_int($value) || $value <= 0 || $value > Money::MAX_MINOR) {
            throw new DomainException('Payment and allocation amounts must be positive integer minor units.');
        }
    }
}

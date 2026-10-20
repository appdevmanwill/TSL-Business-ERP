<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Payment;
use DomainException;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(private SequenceService $seq, private JournalService $journals) {}

    public function post(int $companyId, array $data, ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($companyId, $data, $userId) {
            $company = Company::findOrFail($companyId);
            Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['exchange_rate'] ?? '1');
            $this->positiveMinor($data['amount_minor'] ?? null);
            if (! in_array($data['direction'] ?? '', ['receipt', 'payment'], true)) {
                throw new DomainException('Choose receipt or payment.');
            }
            if (! empty($data['contact_id'])) {
                Contact::where('company_id', $companyId)->findOrFail($data['contact_id']);
            }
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
            $payment = Payment::create([
                'company_id' => $companyId,
                // Validated HTML select values remain strings; compare normalized foreign IDs.
                'contact_id' => isset($data['contact_id']) ? (int) $data['contact_id'] : null,
                'payment_no' => $this->seq->next($companyId, 'payment:'.$data['direction'], $data['direction'] === 'receipt' ? 'RCT-' : 'PAY-'),
                'direction' => $data['direction'],
                'payment_date' => $data['payment_date'],
                'currency' => $data['currency'],
                'exchange_rate' => $data['exchange_rate'] ?? '1',
                'amount_minor' => $data['amount_minor'],
                'unallocated_minor' => $data['amount_minor'] - $allocatedMinor,
                'cash_account_id' => $cash->id,
                'reference' => $data['reference'] ?? null,
                'status' => 'draft',
                'created_by' => $userId,
            ]);
            $basePayment = Money::baseAmount($payment->amount_minor, $payment->exchange_rate);
            if ($basePayment <= 0) {
                throw new DomainException('Payment rounds to zero in the functional currency.');
            }
            $baseControl = $fx = $cumulativePaymentMinor = $baseSettled = 0;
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
                if ($document->currency === $payment->currency && $documentMinor !== $paymentMinor) {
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
                $lineFx = $settlementBase - $documentBase;
                $payment->allocations()->create([
                    'business_document_id' => $document->id,
                    'document_amount_minor' => $documentMinor,
                    'payment_amount_minor' => $paymentMinor,
                    'base_allocated_minor' => $documentBase,
                    'fx_gain_loss_minor' => $lineFx,
                ]);
                $remaining = (int) $document->balance_minor - $documentMinor;
                $document->update([
                    'balance_minor' => $remaining,
                    'status' => $remaining === 0 ? 'paid' : 'posted',
                    'metadata' => array_merge($metadata, ['base_balance_minor' => $baseOutstanding - $documentBase]),
                ]);
                $baseControl += $documentBase;
                $fx += $lineFx;
            }
            $account = fn (string $code) => Account::where('company_id', $companyId)->where('active', true)->where('code', $code)->firstOrFail();
            $receipt = $payment->direction === 'receipt';
            $lines = [['account_id' => $cash->id, 'debit_minor' => $receipt ? $basePayment : 0, 'credit_minor' => $receipt ? 0 : $basePayment, 'memo' => $payment->payment_no]];
            if ($baseControl > 0) {
                $lines[] = ['account_id' => $account($receipt ? '1100' : '2000')->id, 'debit_minor' => $receipt ? 0 : $baseControl, 'credit_minor' => $receipt ? $baseControl : 0, 'memo' => $receipt ? 'AR settlement' : 'AP settlement'];
            }
            $unallocatedBase = $basePayment - $baseSettled;
            if ($unallocatedBase > 0) {
                $lines[] = ['account_id' => $account($receipt ? '2200' : '1250')->id, 'debit_minor' => $receipt ? 0 : $unallocatedBase, 'credit_minor' => $receipt ? $unallocatedBase : 0, 'memo' => $receipt ? 'Customer deposit' : 'Supplier advance'];
            }
            if ($fx !== 0) {
                $debitFx = ($receipt && $fx < 0) || (! $receipt && $fx > 0);
                $lines[] = ['account_id' => $account('6900')->id, 'debit_minor' => $debitFx ? abs($fx) : 0, 'credit_minor' => $debitFx ? 0 : abs($fx), 'memo' => $debitFx ? 'Realized FX loss' : 'Realized FX gain'];
            }
            $this->journals->post($companyId, $payment->payment_date->toDateString(), 'Payment '.$payment->payment_no, $lines, 'payment', $payment->id, $userId, ['currency' => $payment->currency, 'exchange_rate' => (string) $payment->exchange_rate]);
            $payment->update(['status' => 'posted', 'posted_by' => $userId, 'posted_at' => now()]);

            return $payment->load('allocations.document');
        });
    }

    private function positiveMinor(mixed $value): void
    {
        if (! is_int($value) || $value <= 0 || $value > Money::MAX_MINOR) {
            throw new DomainException('Payment and allocation amounts must be positive integer minor units.');
        }
    }
}

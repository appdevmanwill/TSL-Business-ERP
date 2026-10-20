<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\TaxCode;
use DomainException;
use Illuminate\Support\Facades\DB;

class DocumentService
{
    public function __construct(private SequenceService $seq, private JournalService $journals, private AuditService $audit) {}

    public function create(int $companyId, array $data, ?int $userId = null): BusinessDocument
    {
        return DB::transaction(function () use ($companyId, $data, $userId) {
            $type = $data['type'] ?? '';
            $prefix = match ($type) {
                'invoice' => 'INV-', 'bill' => 'BILL-', 'quote' => 'QUO-', 'proforma' => 'PRO-',
                'sales_credit' => 'SCN-', 'purchase_credit' => 'PCN-',
                default => throw new DomainException('Unsupported document type.'),
            };
            if (! empty($data['contact_id'])) {
                Contact::where('company_id', $companyId)->findOrFail($data['contact_id']);
            }
            if (! empty($data['project_id'])) {
                Project::where('company_id', $companyId)->findOrFail($data['project_id']);
            }
            if (! in_array($type, ['sales_credit', 'purchase_credit'], true) && ! empty($data['source_document_id'])) {
                throw new DomainException('Only source credits may reference an originating document.');
            }
            if (in_array($type, ['sales_credit', 'purchase_credit'], true)) {
                $source = BusinessDocument::where('company_id', $companyId)->findOrFail($data['source_document_id'] ?? 0);
                $expected = $type === 'sales_credit' ? 'invoice' : 'bill';
                if ($source->type !== $expected || $source->status !== 'posted' || $source->balance_minor <= 0) {
                    throw new DomainException('Source credit requires an outstanding posted invoice or bill. Refunds and credit on account are not supported.');
                }
                foreach (['contact_id', 'currency', 'exchange_rate'] as $field) {
                    $data[$field] = $source->{$field};
                }
            }
            Money::assertCurrencyRate(Company::findOrFail($companyId)->base_currency, $data['currency'], $data['exchange_rate'] ?? '1');
            if (empty($data['lines']) || count($data['lines']) > 500) {
                throw new DomainException('Provide between one and 500 document lines.');
            }
            $document = BusinessDocument::create([
                'company_id' => $companyId, 'contact_id' => $data['contact_id'] ?? null,
                'project_id' => $data['project_id'] ?? null, 'type' => $type,
                'number' => $this->seq->next($companyId, 'document:'.$type, $prefix), 'status' => 'draft',
                'issue_date' => $data['issue_date'], 'due_date' => $data['due_date'] ?? null,
                'currency' => $data['currency'], 'exchange_rate' => $data['exchange_rate'] ?? '1',
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
                'terms' => $data['terms'] ?? null, 'source_document_id' => $data['source_document_id'] ?? null,
                'created_by' => $userId,
            ]);
            $subtotal = $tax = $total = 0;
            foreach ($data['lines'] as $line) {
                if (! is_int($line['unit_price_minor'] ?? null) || $line['unit_price_minor'] < 0) {
                    throw new DomainException('Unit price must be nonnegative integer minor units.');
                }
                $quantity = Money::fromDecimal($line['quantity'], 4);
                $discount = Money::fromDecimal($line['discount_rate'] ?? '0', 6);
                if ($quantity <= 0 || $discount < 0 || $discount > 1000000) {
                    throw new DomainException('Quantity must be positive and discount between zero and one.');
                }
                if (! empty($line['account_id'])) {
                    $this->detailAccount($companyId, $type, (int) $line['account_id']);
                }
                $gross = Money::multiply($line['unit_price_minor'], Money::toDecimal($quantity, 4));
                $net = Money::multiply($gross, Money::toDecimal(1000000 - $discount, 6));
                $lineTax = 0;
                if (! empty($line['tax_code_id'])) {
                    $code = TaxCode::where('company_id', $companyId)->where('active', true)->findOrFail($line['tax_code_id']);
                    if (Money::fromDecimal($code->rate, 6) < 0 || Money::fromDecimal($code->rate, 6) > 1000000) {
                        throw new DomainException('Tax rate must be between zero and one.');
                    }
                    $lineTax = Money::multiply($net, $code->rate);
                }
                $document->lines()->create([
                    'account_id' => $line['account_id'] ?? null, 'tax_code_id' => $line['tax_code_id'] ?? null,
                    'description' => $line['description'], 'uom' => $line['uom'] ?? null, 'brand' => $line['brand'] ?? null,
                    'quantity' => Money::toDecimal($quantity, 4), 'unit_price_minor' => $line['unit_price_minor'],
                    'discount_rate' => Money::toDecimal($discount, 6), 'subtotal_minor' => $net,
                    'tax_minor' => $lineTax, 'total_minor' => $net + $lineTax,
                ]);
                $subtotal += $net;
                $tax += $lineTax;
                $total += $net + $lineTax;
                if ($total > Money::MAX_MINOR) {
                    throw new DomainException('Document total exceeds the supported range.');
                }
            }
            if ($total <= 0) {
                throw new DomainException('Document total must be positive.');
            }
            $document->update(['subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'total_minor' => $total, 'balance_minor' => $total]);

            return $document->load('lines');
        });
    }

    public function post(BusinessDocument $document, ?int $userId = null): BusinessDocument
    {
        return DB::transaction(function () use ($document, $userId) {
            $document = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            if ($document->status !== 'draft') {
                throw new DomainException('Only draft documents can be posted.');
            }
            if (in_array($document->type, ['quote', 'proforma'], true)) {
                $document->update(['status' => 'approved', 'posted_by' => $userId, 'posted_at' => now()]);

                return $document;
            }
            app(PeriodLockService::class)->assertOpen($document->company_id, $document->issue_date->toDateString());
            $sales = in_array($document->type, ['invoice', 'sales_credit'], true);
            $credit = in_array($document->type, ['sales_credit', 'purchase_credit'], true);
            if (! in_array($document->type, ['invoice', 'bill', 'sales_credit', 'purchase_credit'], true)) {
                throw new DomainException('Unsupported posting type.');
            }
            $baseTotal = Money::baseAmount($document->total_minor, $document->exchange_rate);
            $origin = null;
            if ($credit) {
                $origin = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->source_document_id);
                if ($origin->type !== ($sales ? 'invoice' : 'bill') || $origin->status !== 'posted' || $document->total_minor > $origin->balance_minor || $document->issue_date->lt($origin->issue_date)) {
                    throw new DomainException('Credit must follow its source date and cannot exceed its outstanding source balance.');
                }
                $priorCredits = BusinessDocument::where('company_id', $origin->company_id)->where('source_document_id', $origin->id)->where('type', $document->type)->where('status', 'posted');
                if ($document->tax_minor + (int) (clone $priorCredits)->sum('tax_minor') > $origin->tax_minor || $document->subtotal_minor + (int) (clone $priorCredits)->sum('subtotal_minor') > $origin->subtotal_minor) {
                    throw new DomainException('Source credit cannot reverse more subtotal or VAT than the source document.');
                }
                $metadata = $origin->metadata ?? [];
                $carrying = (int) ($metadata['base_balance_minor'] ?? ($metadata['base_total_minor'] ?? Money::baseAmount($origin->total_minor, $origin->exchange_rate)) - (int) $origin->allocations()->sum('base_allocated_minor'));
                $baseTotal = Money::proportion($carrying, (int) $document->total_minor, (int) $origin->balance_minor);
            }
            if ($baseTotal <= 0 && ! $credit) {
                throw new DomainException('Document rounds to zero in functional currency.');
            }
            $baseTax = Money::baseAmount($document->tax_minor, $document->exchange_rate);
            if ($origin) {
                // Apportion VAT against the original posted VAT, not independently rounded credits.
                $previous = BusinessDocument::where('company_id', $origin->company_id)->where('source_document_id', $origin->id)->where('type', $document->type)->where('status', 'posted')->get();
                $creditedTax = (int) $previous->sum('tax_minor');
                $reversedBaseTax = (int) $previous->sum(fn ($creditDocument) => (int) ($creditDocument->metadata['base_tax_minor'] ?? Money::baseAmount($creditDocument->tax_minor, $creditDocument->exchange_rate)));
                $originalBaseTax = (int) ($origin->metadata['base_tax_minor'] ?? Money::baseAmount($origin->tax_minor, $origin->exchange_rate));
                $baseTax = $origin->tax_minor > 0 ? Money::proportion($originalBaseTax, $creditedTax + (int) $document->tax_minor, (int) $origin->tax_minor) - $reversedBaseTax : 0;
            }
            if ($baseTax < 0 || $baseTax > $baseTotal) {
                throw new DomainException('Credit VAT rounding requires source review before posting.');
            }
            $baseSubtotal = $baseTotal - $baseTax;
            $account = fn (string $code) => Account::where('company_id', $document->company_id)->where('active', true)->where('code', $code)->firstOrFail();
            $control = $account($sales ? '1100' : '2000');
            $controlDebit = $sales !== $credit;
            $controlLine = ['account_id' => $control->id, 'debit_minor' => $controlDebit ? $baseTotal : 0, 'credit_minor' => $controlDebit ? 0 : $baseTotal, 'memo' => $document->number];
            $lines = $baseTotal > 0 ? [$controlLine] : [];
            $cumulative = $assigned = 0;
            $baseDetails = $detailSubtotals = [];
            foreach ($document->lines as $line) {
                $detail = $line->account_id ? $this->detailAccount($document->company_id, $document->type, $line->account_id) : $account($sales ? '4000' : '6000');
                $detailSubtotals[$detail->id] = ($detailSubtotals[$detail->id] ?? 0) + (int) $line->subtotal_minor;
                $cumulative += $line->subtotal_minor;
                $target = $document->subtotal_minor > 0 ? Money::proportion($baseSubtotal, $cumulative, (int) $document->subtotal_minor) : 0;
                $amount = $target - $assigned;
                $assigned = $target;
                $baseDetails[$detail->id] = ($baseDetails[$detail->id] ?? 0) + $amount;
                if ($amount > 0) {
                    $lines[] = ['account_id' => $detail->id, 'debit_minor' => $controlDebit ? 0 : $amount, 'credit_minor' => $controlDebit ? $amount : 0, 'memo' => $line->description];
                }
            }
            if ($origin) {
                // Reverse each original account bucket using its original functional-currency amount.
                // Any carrying-value rounding difference is explicit rather than moved into revenue/VAT.
                $sourceMinor = $origin->metadata['detail_subtotals'] ?? null;
                $sourceBase = $origin->metadata['base_details'] ?? null;
                if (! is_array($sourceMinor) || ! is_array($sourceBase)) {
                    throw new DomainException('Source account provenance requires review before crediting this historical document.');
                }
                $lines = $baseTotal > 0 ? [$controlLine] : [];
                $baseDetails = [];
                foreach ($detailSubtotals as $accountId => $minor) {
                    $originalMinor = (int) ($sourceMinor[$accountId] ?? 0);
                    $previousMinor = (int) $previous->sum(fn ($creditDocument) => (int) ($creditDocument->metadata['detail_subtotals'][$accountId] ?? 0));
                    $previousBase = (int) $previous->sum(fn ($creditDocument) => (int) ($creditDocument->metadata['base_details'][$accountId] ?? 0));
                    if ($originalMinor <= 0 || $previousMinor + $minor > $originalMinor) {
                        throw new DomainException('Credit line accounts and amounts must match the original source account balances.');
                    }
                    $amount = Money::proportion((int) $sourceBase[$accountId], $previousMinor + $minor, $originalMinor) - $previousBase;
                    $baseDetails[$accountId] = $amount;
                    if ($amount > 0) {
                        $lines[] = ['account_id' => (int) $accountId, 'debit_minor' => $sales ? $amount : 0, 'credit_minor' => $sales ? 0 : $amount, 'memo' => 'Source account reversal'];
                    }
                }
                $rounding = array_sum($baseDetails) + $baseTax - $baseTotal;
                if ($rounding !== 0) {
                    $debit = $sales ? $rounding < 0 : $rounding > 0;
                    $lines[] = ['account_id' => $account('6900')->id, 'debit_minor' => $debit ? abs($rounding) : 0, 'credit_minor' => $debit ? 0 : abs($rounding), 'memo' => 'Source credit carrying value rounding'];
                }
            }
            if ($baseTax > 0) {
                $lines[] = ['account_id' => $account($sales ? '2100' : '1150')->id, 'debit_minor' => $controlDebit ? 0 : $baseTax, 'credit_minor' => $controlDebit ? $baseTax : 0, 'memo' => $sales ? 'Output VAT' : 'Input VAT'];
            }
            if ($lines) {
                $this->journals->post($document->company_id, $document->issue_date->toDateString(), 'Post '.$document->type.' '.$document->number, $lines, 'business_document', $document->id, $userId, ['currency' => $document->currency, 'exchange_rate' => (string) $document->exchange_rate]);
            }
            $document->update(['status' => 'posted', 'posted_by' => $userId, 'posted_at' => now(), 'balance_minor' => $credit ? 0 : $document->total_minor, 'metadata' => array_merge($document->metadata ?? [], ['ledger_effect' => $lines ? 'posted_journal' : 'zero_functional_value', 'base_total_minor' => $baseTotal, 'base_tax_minor' => $baseTax, 'base_details' => $baseDetails, 'detail_subtotals' => $detailSubtotals, 'base_balance_minor' => $credit ? 0 : $baseTotal])]);
            if ($origin) {
                $remaining = $origin->balance_minor - $document->total_minor;
                $origin->update(['balance_minor' => $remaining, 'status' => $remaining === 0 ? 'paid' : 'posted', 'metadata' => array_merge($origin->metadata ?? [], ['base_balance_minor' => $carrying - $baseTotal])]);
            }
            $this->audit->record('document.posted', $document, [], ['status' => 'posted'], [], $document->company_id, $userId);

            return $document->fresh('lines');
        });
    }

    private function detailAccount(int $companyId, string $type, int $id): Account
    {
        $account = Account::where('company_id', $companyId)->where('active', true)->findOrFail($id);
        $allowed = in_array($type, ['bill', 'purchase_credit'], true) ? ['expense', 'cost_of_sales', 'asset'] : ['income', 'other_income'];
        if (! in_array($account->type, $allowed, true) || in_array($account->subtype, ['cash', 'bank', 'receivable', 'payable', 'tax'], true)) {
            throw new DomainException('Select an appropriate detail account; control accounts cannot be used as document lines.');
        }

        return $account;
    }
}

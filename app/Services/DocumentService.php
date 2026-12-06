<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\BusinessDocumentLine;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DocumentTemplate;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\Signatory;
use App\Models\TaxCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class DocumentService
{
    public const CATALOG_TYPES = ['invoice', 'quote', 'proforma', 'bill'];

    public function __construct(private SequenceService $seq, private JournalService $journals, private AuditService $audit) {}

    public function calculate(int $companyId, string $type, array $lines, ?string $date = null, ?array $accounting = null, ?BusinessDocument $draft = null): array
    {
        if ($accounting !== null) {
            return $this->calculateDocument($companyId, $type, $lines, $date, $accounting, $draft);
        }
        if (! in_array($type, array_keys(DocumentPresentationService::TITLES), true)) {
            throw new DomainException('Unsupported document type.');
        }
        if ($lines === [] || count($lines) > 500) {
            throw new DomainException('Provide between one and 500 document lines.');
        }
        $subtotal = $tax = $total = 0;
        $calculated = [];
        $newDefaultAccount = null;
        $catalog = $this->catalog($companyId, $type, $lines, $draft);
        foreach ($lines as $line) {
            if (! is_int($line['unit_price_minor'] ?? null) || $line['unit_price_minor'] < 0) {
                throw new DomainException('Unit price must be nonnegative integer minor units.');
            }
            $quantity = Money::fromDecimal($line['quantity'], 4);
            $discount = Money::fromDecimal($line['discount_rate'] ?? '0', 6);
            if ($quantity <= 0 || $discount < 0 || $discount > 1000000) {
                throw new DomainException('Quantity must be positive and discount between zero and one.');
            }
            $line['account_id'] = $line['account_id'] ?? ($newDefaultAccount ??= app(ClassificationDefaults::class)->values($companyId)[in_array($type, ['bill', 'purchase_credit'], true) ? 'bill' : 'invoice']);
            if ($line['account_id'] !== null) {
                $this->detailAccount($companyId, $type, (int) $line['account_id']);
            }
            $gross = Money::multiply($line['unit_price_minor'], Money::toDecimal($quantity, 4));
            $net = Money::multiply($gross, Money::toDecimal(1000000 - $discount, 6));
            $lineTax = 0;
            $taxSnapshot = null;
            if (! empty($line['tax_code_id'])) {
                $code = TaxCode::where('company_id', $companyId)->where('active', true)->findOrFail($line['tax_code_id']);
                app(TaxCodeService::class)->assertUsable($code, $date ?? Company::findOrFail($companyId)->localNow()->toDateString(), $type);
                if (Money::fromDecimal($code->rate, 6) < 0 || Money::fromDecimal($code->rate, 6) > 1000000) {
                    throw new DomainException('Tax rate must be between zero and one.');
                }
                $lineTax = Money::multiply($net, $code->rate);
                $taxSnapshot = $code->only(['code', 'name', 'rate']);
            }
            if (! is_string($line['description'] ?? null) || trim($line['description']) === '' || mb_strlen($line['description']) > 4000) {
                throw new DomainException('Each item needs a description of no more than 4,000 characters.');
            }
            $custom = $line['custom_values'] ?? [];
            validator(['custom_values' => $custom], ['custom_values' => 'array|max:3',
                'custom_values.*' => 'nullable|string|max:250'])->validate();
            foreach (array_keys($custom) as $key) {
                if (! preg_match('/^[a-z][a-z0-9_]{0,23}$/D', (string) $key)) {
                    throw new DomainException('Invalid custom item column.');
                }
            }
            $result = [
                'account_id' => $line['account_id'] ?? null, 'tax_code_id' => $line['tax_code_id'] ?? null,
                'description' => $line['description'], 'uom' => $line['uom'] ?? null, 'brand' => $line['brand'] ?? null,
                'quantity' => Money::toDecimal($quantity, 4), 'unit_price_minor' => $line['unit_price_minor'],
                'discount_rate' => Money::toDecimal($discount, 6), 'subtotal_minor' => $net,
                'tax_minor' => $lineTax, 'total_minor' => $net + $lineTax,
                'metadata' => ['custom_values' => $custom, 'tax' => $taxSnapshot],
            ];
            if (isset($line['product_id'])) {
                $productId = (int) $line['product_id'];
                $result += ['product_id' => $productId, 'sku_snapshot' => $catalog[$productId]];
            }
            $calculated[] = $result;
            // Check before addition: aggregate integer precision must remain safe for browser clients too.
            if ($net > Money::MAX_MINOR - $subtotal || $lineTax > Money::MAX_MINOR - $tax
                || $net > Money::MAX_MINOR - $lineTax || $net + $lineTax > Money::MAX_MINOR - $total) {
                throw new DomainException('Document total exceeds the supported range.');
            }
            $subtotal += $net;
            $tax += $lineTax;
            $total += $net + $lineTax;
        }
        if ($total <= 0) {
            throw new DomainException('Document total must be positive.');
        }

        return ['lines' => $calculated, 'subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'total_minor' => $total];
    }

    private function catalog(int $companyId, string $type, array $lines, ?BusinessDocument $draft): array
    {
        $ids = array_values(array_filter(array_column($lines, 'product_id'), fn ($id) => $id !== null));
        if ($ids === []) {
            return [];
        }
        if (! in_array($type, self::CATALOG_TYPES, true) || array_filter($ids, fn ($id) => ! filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Choose a valid catalog item for this document type.');
        }
        $ids = array_unique(array_map('intval', $ids));
        $previous = $draft?->lines()->whereIn('product_id', $ids)->pluck('sku_snapshot', 'product_id')->all() ?? [];
        $available = Product::where('company_id', $companyId)->whereIn('id', $ids)
            ->where(fn ($query) => $query->where('active', true)->orWhereIn('id', array_keys($previous)))->pluck('sku', 'id')->all();
        if (count($available) !== count($ids)) {
            throw new DomainException('Select an active catalog item from this company.');
        }

        return array_replace($available, $previous);
    }

    /** Apply one document discount, then one VAT calculation, allocating exact minor units to ledger lines. */
    private function calculateDocument(int $companyId, string $type, array $lines, ?string $date, array $input, ?BusinessDocument $draft): array
    {
        $lines = array_values($lines);
        $input = validator(['accounting' => $input], [
            'accounting' => 'array:account_id,sales_category,discount_type,discount_value,tax_code_id,tax_mode',
            'accounting.account_id' => 'nullable|integer', 'accounting.sales_category' => 'nullable|string|max:100',
            'accounting.discount_type' => 'required|in:none,percentage,fixed', 'accounting.discount_value' => 'nullable|numeric|min:0',
            'accounting.tax_code_id' => 'nullable|integer',
            'accounting.tax_mode' => 'nullable|in:document,line',
        ])->validate()['accounting'];
        $perLine = ($input['tax_mode'] ?? null) === 'line';
        if (! $perLine) {
            unset($input['tax_mode']);
        } elseif (! empty($input['tax_code_id'])) {
            throw new DomainException('Choose either document VAT or per-line VAT.');
        }
        $input = array_replace(['account_id' => null, 'sales_category' => '', 'discount_value' => '0', 'tax_code_id' => null], $input);
        // An explicit document configuration replaces line settings; never stack both systems.
        $plain = array_map(fn ($line) => array_replace($line, ['account_id' => $input['account_id'], 'tax_code_id' => null, 'discount_rate' => '0']), $lines);
        $base = $this->calculate($companyId, $type, $plain, $date, draft: $draft);
        $gross = $base['subtotal_minor'];
        $value = (string) ($input['discount_value'] ?? '0');
        if ($input['discount_type'] === 'percentage') {
            $percent = Money::fromDecimal($value, 6);
            if ($percent > 100000000) {
                throw new DomainException('Document discount percentage cannot exceed 100.');
            }
            $discount = Money::proportion($gross, $percent, 100000000);
        } else {
            $discount = $input['discount_type'] === 'fixed' ? Money::fromDecimal($value) : 0;
        }
        if ($discount >= $gross) {
            throw new DomainException('Document discount must leave a positive net amount.');
        }
        $net = $gross - $discount;
        $tax = 0;
        $taxSnapshot = null;
        $codes = $perLine ? app(DocumentLineVat::class)->codes($companyId, $type, $date ?? Company::findOrFail($companyId)->localNow()->toDateString(), $lines) : [];
        if (! empty($input['tax_code_id'])) {
            $code = TaxCode::where('company_id', $companyId)->where('active', true)->findOrFail($input['tax_code_id']);
            app(TaxCodeService::class)->assertUsable($code, $date ?? Company::findOrFail($companyId)->localNow()->toDateString(), $type);
            $rate = Money::fromDecimal($code->rate, 6);
            if ($rate < 0 || $rate > 1000000) {
                throw new DomainException('Tax rate must be between zero and one.');
            }
            $tax = Money::multiply($net, $code->rate);
            $taxSnapshot = $code->only(['code', 'name', 'rate']);
        }
        if ($net > Money::MAX_MINOR - $tax) {
            throw new DomainException('Document total exceeds the supported range.');
        }
        $grossCumulative = $netAssigned = $taxAssigned = 0;
        foreach ($base['lines'] as $index => &$line) {
            $lineGross = $line['subtotal_minor'];
            $grossCumulative += $lineGross;
            $targetNet = Money::proportion($net, $grossCumulative, $gross);
            $line['subtotal_minor'] = $targetNet - $netAssigned;
            if ($perLine) {
                $line['tax_code_id'] = isset($lines[$index]['tax_code_id']) ? (int) $lines[$index]['tax_code_id'] : null;
                $taxSnapshot = $codes[$line['tax_code_id']] ?? null;
                $line['tax_minor'] = $taxSnapshot ? Money::multiply($line['subtotal_minor'], $taxSnapshot['rate']) : 0;
                $tax = SupportedMinor::sum([$tax, $line['tax_minor']]);
            } else {
                $targetTax = Money::proportion($tax, $grossCumulative, $gross);
                $line['tax_minor'] = $targetTax - $taxAssigned;
                $line['tax_code_id'] = $input['tax_code_id'] ?: null;
                $taxAssigned = $targetTax;
            }
            $line['total_minor'] = $line['subtotal_minor'] + $line['tax_minor'];
            $line['metadata'] += ['gross_subtotal_minor' => $lineGross, 'document_discount_minor' => $lineGross - $line['subtotal_minor'],
                'sales_category' => $input['sales_category'] ?: null];
            $line['metadata']['tax'] = $taxSnapshot;
            $netAssigned = $targetNet;
        }
        unset($line);
        $base['subtotal_minor'] = $net;
        $base['tax_minor'] = $tax;
        $base['total_minor'] = SupportedMinor::sum([$net, $tax]);
        $base['document_adjustments'] = ['input' => $input, 'gross_subtotal_minor' => $gross, 'discount_minor' => $discount,
            'net_subtotal_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $net + $tax];

        return $base;
    }

    private function validatedData(int $companyId, array $data, BusinessDocument|PurchaseRequest|null $previous = null, bool $linkedStockReturn = false): array
    {
        $type = $data['type'] ?? '';
        if (! in_array($type, array_keys(DocumentPresentationService::TITLES), true)) {
            throw new DomainException('Unsupported document type.');
        }
        if (! empty($data['contact_id'])) {
            Contact::where('company_id', $companyId)->findOrFail($data['contact_id']);
        }
        if (! empty($data['project_id']) && ! in_array($type, ['sales_credit', 'purchase_credit'], true)) {
            $project = Project::where('company_id', $companyId)->findOrFail($data['project_id']);
            if (in_array($project->status, ['archived', 'cancelled'], true)) {
                throw new DomainException('Reactivate this project or choose an active project before creating or editing new work.');
            }
        }
        if ($type === 'invoice' && $previous instanceof BusinessDocument && ! array_key_exists('service_contract_id', $data)) {
            $data['service_contract_id'] = $previous->service_contract_id;
        }
        if (! empty($data['service_contract_id'])) {
            if ($type !== 'invoice' || empty($data['issue_date']) || ! \App\Models\ServiceContract::where('company_id', $companyId)->where('status', 'active')
                ->where('project_id', $data['project_id'] ?? null)->where('agreed_on', '<=', $data['issue_date'])
                ->whereKey($data['service_contract_id'])->exists()) {
                throw new DomainException('Choose an active service contract for the invoice project.');
            }
        }
        if (! in_array($type, ['sales_credit', 'purchase_credit'], true) && ! empty($data['source_document_id'])) {
            throw new DomainException('Only source credits may reference an originating document.');
        }
        if (in_array($type, ['sales_credit', 'purchase_credit'], true)) {
            $source = BusinessDocument::where('company_id', $companyId)->findOrFail($data['source_document_id'] ?? 0);
            $expected = $type === 'sales_credit' ? 'invoice' : 'bill';
            $eligible = $linkedStockReturn && $type === 'purchase_credit'
                ? in_array($source->status, ['posted', 'paid'], true)
                : $source->status === 'posted' && $source->balance_minor > 0;
            if ($source->type !== $expected || ! $eligible) {
                throw new DomainException('Source credit requires an outstanding posted invoice or bill. Refunds and credit on account are not supported.');
            }
            foreach (['contact_id', 'currency', 'exchange_rate', 'project_id', ...FinancialDimensions::FIELDS] as $field) {
                $data[$field] = $source->{$field};
            }
            $data['service_contract_id'] = $type === 'sales_credit' ? $source->service_contract_id : null;
            if ($source->customer_snapshot) {
                $data['contact_mode'] = 'manual';
                $data['customer'] = $source->customer_snapshot;
            }
            $data['save_customer'] = false;
        } else {
            $data = array_replace($data, app(FinancialDimensions::class)->forDraft($companyId, $data, $previous));
        }
        $defaults = app(DocumentSettingsService::class)->defaults($companyId);
        $data['currency'] = $data['currency'] ?? ($defaults['currency'] ?? Company::findOrFail($companyId)->base_currency);
        if (! in_array($data['currency'], app(DocumentSettingsService::class)->enabledCurrencies($companyId), true)) {
            throw new DomainException('Enable this currency in Document Settings before using it on a new or edited draft.');
        }
        if (empty($data['exchange_rate'])) {
            $data['exchange_rate'] = app(DocumentSettingsService::class)->resolveRate($companyId, $data['currency'], $data['issue_date']);
            if ($data['exchange_rate'] === null) {
                throw new DomainException('Set a manual exchange rate for this currency and issue date.');
            }
        }
        Money::assertCurrencyRate(Company::findOrFail($companyId)->base_currency, $data['currency'], $data['exchange_rate']);
        $data['terms'] = $data['terms'] ?? ($defaults['terms'] ?? null);
        $data['notes'] = $data['notes'] ?? ($defaults['notes'] ?? null);
        if (empty($data['due_date']) && ! array_key_exists('due_date', $data) && ($defaults['due_days'] ?? 0) > 0) {
            $data['due_date'] = CarbonImmutable::parse($data['issue_date'])->addDays($defaults['due_days'])->toDateString();
        }

        return $data;
    }

    private function saveCustomer(int $companyId, array $data, array $snapshot, ?int $userId, ?BusinessDocument $previous = null): ?int
    {
        if (! ($data['save_customer'] ?? false)) {
            return ($data['contact_mode'] ?? '') === 'manual' && ! in_array($data['type'], ['sales_credit', 'purchase_credit'], true) ? null : (! empty($data['contact_id']) ? (int) $data['contact_id'] : null);
        }
        $user = $userId ? User::find($userId) : null;
        abort_unless($user && $user->hasPermission($companyId, 'contacts.manage'), 403);
        if (($data['contact_mode'] ?? null) !== 'manual' || empty($snapshot['name'])) {
            throw new DomainException('Enter customer details before saving them as a contact.');
        }
        // Repeated updates of the same draft must not manufacture duplicate master contacts.
        if ($previous?->contact_id && ($previous->metadata['customer_saved_from_document'] ?? false)) {
            return (int) $previous->contact_id;
        }
        $contact = Contact::create([
            'company_id' => $companyId, 'type' => in_array($data['type'], ['bill', 'purchase_credit'], true) ? 'supplier' : 'customer',
            'name' => $snapshot['name'], 'address' => $snapshot['address'] ?? null, 'email' => $snapshot['email'] ?? null,
            'phone' => $snapshot['phone'] ?? null, 'tax_id' => $snapshot['tax_id'] ?? null, 'currency' => $data['currency'],
            'metadata' => ['contact_person' => $snapshot['contact_person'] ?? null],
        ]);
        $this->audit->record('contact.created_from_document', $contact, [], ['name' => $contact->name], [], $companyId, $userId);

        return $contact->id;
    }

    public function preview(int $companyId, array $data, ?BusinessDocument $previous = null): BusinessDocument
    {
        if ($previous && ($previous->company_id !== $companyId || $previous->status !== 'draft')) {
            throw new DomainException('Only an available draft in this company can be previewed for editing.');
        }
        $this->assertRevision($previous, $data);
        $data = $this->validatedData($companyId, $data, $previous);
        $totals = $this->documentTotals($companyId, $data, $previous);
        $presentation = app(DocumentPresentationService::class)->prepare($companyId, $data, $previous);
        $this->assertPresentation($presentation, $data);
        $document = new BusinessDocument($presentation + Arr::only($data, [
            'type', 'contact_id', 'project_id', 'issue_date', 'due_date', 'currency', 'exchange_rate', 'reference', 'notes', 'terms', ...FinancialDimensions::FIELDS,
        ]) + ['company_id' => $companyId, 'number' => $previous?->number ?? 'DRAFT PREVIEW', 'status' => 'draft', 'revision_number' => $previous?->revision_number ?? 1,
            'subtotal_minor' => $totals['subtotal_minor'], 'tax_minor' => $totals['tax_minor'], 'total_minor' => $totals['total_minor']]);
        $document->metadata = ['document_adjustments' => $totals['document_adjustments'] ?? null];
        $document->setRelation('lines', collect($totals['lines'])->map(fn ($line) => new BusinessDocumentLine($line)));
        $document->setAttribute('calculation_hash', $this->calculationHash($totals));
        $document->setAttribute('presentation_hash', app(DocumentPresentationService::class)->fingerprint($presentation));
        if (! empty($previous?->metadata['clone_warning'])) {
            $document->metadata = array_merge($document->metadata ?? [], ['clone_warning' => $previous->metadata['clone_warning']]);
        }

        return $document;
    }

    private function documentTotals(int $companyId, array $data, ?BusinessDocument $draft = null): array
    {
        if (in_array($data['type'], ['sales_credit', 'purchase_credit'], true)) {
            $source = BusinessDocument::where('company_id', $companyId)->findOrFail($data['source_document_id']);
            $matcher = app(ProcurementBillMatcher::class);
            $allocated = $matcher->usesAllocatedCredit($source, $data['lines']);
            if (DocumentLineVat::applies($source) || $allocated) {
                if ($data['issue_date'] < $source->issue_date->toDateString()) {
                    throw new DomainException('The credit date must follow or equal the source date.');
                }

                return app(DocumentLineVat::class)->credit($source, $data['lines'], purchaseBasis: $allocated ? $matcher->ordinaryCreditBasis($source) : null);
            }
        }
        if (array_filter(array_column($data['lines'], 'source_line_id'))) {
            throw new DomainException('Original line selection applies to per-line VAT or consolidated supplier bill credits.');
        }

        return $this->calculate($companyId, $data['type'], $data['lines'], $data['issue_date'], $data['accounting'] ?? null, $draft);
    }

    private function assertRevision(?BusinessDocument $document, array $data): void
    {
        if ($document && (int) $document->revision_number > 1) {
            app(DocumentRevisionService::class)->assertToken($document, $data['expected_revision'] ?? null);
        }
        if ($document && isset($data['expected_revision']) && ! hash_equals($document->draftRevision(), $data['expected_revision'])) {
            throw new DomainException('This draft changed in another session. Reload it before previewing or saving further changes.');
        }
    }

    private function calculationHash(array $totals): string
    {
        return hash('sha256', json_encode($totals, JSON_THROW_ON_ERROR));
    }

    private function assertPresentation(array $presentation, array $data): void
    {
        if (isset($data['expected_presentation_hash']) && ! hash_equals(app(DocumentPresentationService::class)->fingerprint($presentation), $data['expected_presentation_hash'])) {
            throw new DomainException('Company, customer or presentation details changed since your preview. Preview again before saving.');
        }
    }

    private function assertCalculation(array $totals, array $data): void
    {
        if (isset($data['expected_calculation_hash']) && ! hash_equals($this->calculationHash($totals), $data['expected_calculation_hash'])) {
            throw new DomainException('The calculation changed since your preview. Preview the document again and review its VAT and totals before saving.');
        }
    }

    public function create(int $companyId, array $data, ?int $userId = null, BusinessDocument|PurchaseRequest|null $allocationSource = null,
        ?InventoryOperation $supplierReturn = null): BusinessDocument
    {
        return DB::transaction(function () use ($companyId, $data, $userId, $allocationSource, $supplierReturn) {
            abort_if(($allocationSource && $allocationSource->company_id !== $companyId) || ($supplierReturn && $supplierReturn->company_id !== $companyId), 404);
            $data = $this->validatedData($companyId, $data, $allocationSource, linkedStockReturn: $supplierReturn !== null);
            if ($supplierReturn) {
                $sourceBill = BusinessDocument::where('company_id', $companyId)->findOrFail($data['source_document_id']);
                $returnAllocation = app(ProcurementBillMatcher::class)->linkedReturnAllocation($sourceBill, $supplierReturn->id);
                if ($returnAllocation) {
                    $data = array_replace($data, Arr::only((array) $returnAllocation, ['project_id', ...FinancialDimensions::FIELDS]));
                }
            }
            $totals = $supplierReturn
                ? app(BilledSupplierReturns::class)->totals($supplierReturn, $sourceBill)
                : $this->documentTotals($companyId, $data);
            if ($supplierReturn) {
                $data['lines'] = $totals['lines'];
            }
            $this->assertCalculation($totals, $data);
            $presentation = app(DocumentPresentationService::class)->prepare($companyId, $data);
            $this->assertPresentation($presentation, $data);
            $contactId = $this->saveCustomer($companyId, $data, $presentation['customer_snapshot'], $userId);
            $prefix = ['invoice' => 'INV-', 'bill' => 'BILL-', 'quote' => 'QUO-', 'proforma' => 'PRO-', 'sales_credit' => 'SCN-', 'purchase_credit' => 'PCN-'][$data['type']];
            $document = BusinessDocument::create($presentation + Arr::only($data, [
                'project_id', 'service_contract_id', 'type', 'issue_date', 'due_date', 'currency', 'exchange_rate', 'reference', 'notes', 'terms', 'source_document_id', ...FinancialDimensions::FIELDS,
            ]) + [
                'company_id' => $companyId, 'contact_id' => $contactId, 'status' => 'draft',
                'number' => $this->seq->next($companyId, 'document:'.$data['type'], $prefix), 'created_by' => $userId,
                'subtotal_minor' => $totals['subtotal_minor'], 'tax_minor' => $totals['tax_minor'], 'total_minor' => $totals['total_minor'],
                'balance_minor' => $totals['total_minor'], 'metadata' => ['customer_saved_from_document' => (bool) ($data['save_customer'] ?? false), 'document_adjustments' => $totals['document_adjustments'] ?? null],
            ]);
            if ($supplierReturn) {
                $document->forceFill(['inventory_supplier_return_id' => $supplierReturn->id])->save();
            }
            $document->lines()->createMany($totals['lines']);
            $this->audit->record('document.created', $document, [], ['status' => 'draft', 'total_minor' => $document->total_minor], [], $companyId, $userId);

            return $document->load('lines');
        });
    }

    public function updateDraft(BusinessDocument $document, array $data, ?int $userId = null): BusinessDocument
    {
        return DB::transaction(function () use ($document, $data, $userId) {
            $document = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            if ($document->inventory_supplier_return_id) {
                throw new DomainException('Cancel and regenerate a linked supplier credit if its evidence or date changes.');
            }
            if ($document->status !== 'draft' || $document->signature_confirmation) {
                throw new DomainException('Only unsigned drafts can be edited. Duplicate this document to create a new draft.');
            }
            if ((int) $document->revision_number > 1) {
                app(DocumentRevisionService::class)->assertEditable($document, User::findOrFail($userId), true);
            }
            $this->assertRevision($document, $data);
            $data['type'] = $document->type;
            $data = $this->validatedData($document->company_id, $data, $document);
            $totals = $this->documentTotals($document->company_id, $data, $document);
            $this->assertCalculation($totals, $data);
            $presentation = app(DocumentPresentationService::class)->prepare($document->company_id, $data, $document);
            $this->assertPresentation($presentation, $data);
            $contactId = $this->saveCustomer($document->company_id, $data, $presentation['customer_snapshot'], $userId, $document);
            $before = $document->only(['subtotal_minor', 'tax_minor', 'total_minor', 'service_contract_id', ...FinancialDimensions::FIELDS]);
            $document->update($presentation + Arr::only($data, [
                'project_id', 'service_contract_id', 'issue_date', 'due_date', 'currency', 'exchange_rate', 'reference', 'notes', 'terms', 'source_document_id', ...FinancialDimensions::FIELDS,
            ]) + ['contact_id' => $contactId, 'subtotal_minor' => $totals['subtotal_minor'], 'tax_minor' => $totals['tax_minor'],
                'total_minor' => $totals['total_minor'], 'balance_minor' => $totals['total_minor'],
                'metadata' => array_merge($document->metadata ?? [], ['document_adjustments' => $totals['document_adjustments'] ?? null, 'customer_saved_from_document' => ((bool) ($data['save_customer'] ?? false) || ($contactId === $document->contact_id && (bool) ($document->metadata['customer_saved_from_document'] ?? false)))])]);
            $document->lines()->delete();
            $document->lines()->createMany($totals['lines']);
            if ($document->type === 'bill') {
                app(ProcurementBillMatcher::class)->assertConsolidatedDraftTerms($document);
            }
            $this->audit->record('document.updated', $document, $before, $document->only(array_keys($before)), [], $document->company_id, $userId);

            return $document->fresh('lines');
        });
    }

    public function duplicate(BusinessDocument $source, ?int $userId = null): BusinessDocument
    {
        return DB::transaction(function () use ($source, $userId) {
            $source = BusinessDocument::where('company_id', $source->company_id)->lockForUpdate()->findOrFail($source->id);
            if (in_array($source->type, ['sales_credit', 'purchase_credit'], true)) {
                throw new DomainException('Create a new source credit from its outstanding invoice or bill; credits cannot be duplicated.');
            }

            return $this->copyDraft($source, $source->type, $userId);
        });
    }

    public function convertToInvoice(BusinessDocument $source, ?int $userId = null, ?string $expectedRevision = null): BusinessDocument
    {
        return DB::transaction(function () use ($source, $userId, $expectedRevision) {
            $source = BusinessDocument::where('company_id', $source->company_id)->lockForUpdate()->findOrFail($source->id);
            $approvalPolicy = app(DocumentApprovalPolicy::class);
            if ($approvalPolicy->enabled($source->company_id, lock: true)) {
                $approvalPolicy->assertReviewed($source);
            }
            if ((int) $source->revision_number > 1) {
                app(DocumentRevisionService::class)->assertToken($source, $expectedRevision);
                abort_unless((int) ($source->metadata['approval']['revision_number'] ?? 0) === (int) $source->revision_number, 422, 'Approve the current revision before conversion.');
            }
            if (! in_array($source->type, ['quote', 'proforma'], true) || $source->status !== 'approved') {
                throw new DomainException('Approve a quotation or proforma before converting it to an invoice.');
            }
            if (BusinessDocument::where('company_id', $source->company_id)->where('converted_from_document_id', $source->id)->exists()) {
                throw new DomainException('This document already has a linked invoice. Open that invoice instead.');
            }
            $invoice = $this->copyDraft($source, 'invoice', $userId);
            $invoice->update(['converted_from_document_id' => $source->id]);
            $this->audit->record('document.converted', $invoice, [], ['source_id' => $source->id, 'status' => 'draft'], [], $source->company_id, $userId);

            return $invoice;
        });
    }

    public function copyScheduledInvoice(BusinessDocument $source, int $userId, string $issueOn, string $dueOn): BusinessDocument
    {
        $rate = app(DocumentSettingsService::class)->resolveRate($source->company_id, $source->currency, $issueOn);
        if ($rate === null) {
            throw new DomainException('Enable the invoice currency and configure an exchange rate effective on the new draft issue date.');
        }

        return $this->copyDraft($source, 'invoice', $userId, ['issue_date' => $issueOn, 'due_date' => $dueOn, 'exchange_rate' => $rate]);
    }

    private function copyDraft(BusinessDocument $source, string $type, ?int $userId, array $scheduleDates = []): BusinessDocument
    {
        $source->load('lines');
        foreach ($source->lines as $line) {
            if (($line->tax_code_id && ! TaxCode::where('company_id', $source->company_id)->where('active', true)->whereKey($line->tax_code_id)->exists())
                || (! $line->tax_code_id && $line->tax_minor > 0)) {
                throw new DomainException('The source uses unavailable tax configuration. Review or reactivate its tax code before copying; VAT will not be silently removed.');
            }
            if ($line->account_id && ! Account::where('company_id', $source->company_id)->where('active', true)->whereKey($line->account_id)->exists()) {
                throw new DomainException('The source uses an inactive account. Review or reactivate that account before copying; account classification will not be changed automatically.');
            }
        }
        $data = $source->only(['contact_id', 'project_id', 'currency', 'exchange_rate', 'reference', 'notes', 'terms']) + FinancialDimensions::recorded($source);
        if ($type === 'invoice' && $source->type === 'invoice') {
            $data['service_contract_id'] = $source->service_contract_id ?? \App\Models\ContractMovement::where('business_document_id', $source->id)
                ->where('kind', 'invoice')->where('status', 'posted')->value('service_contract_id');
        }
        $data += ['type' => $type, 'issue_date' => Company::findOrFail($source->company_id)->localNow()->toDateString(),
            'due_date' => null, 'presentation' => $source->presentation['layout'] ?? [],
            'payment_terms' => $source->presentation['payment_terms'] ?? ['mode' => 'text', 'text' => '', 'stages' => []],
            'bank_account_ids' => BankAccount::where('company_id', $source->company_id)->where('active', true)
                ->whereIn('id', $source->presentation['bank_account_ids'] ?? [])->pluck('id')->all(),
            'signatory_ids' => Signatory::where('company_id', $source->company_id)->where('active', true)
                ->whereIn('id', $source->presentation['signatory_ids'] ?? [])->pluck('id')->all(),
            'template_id' => DocumentTemplate::where('company_id', $source->company_id)->where('active', true)
                ->whereKey($source->presentation['template_id'] ?? 0)->value('id')];
        if ($type !== $source->type && ($data['presentation']['title'] ?? '') === DocumentPresentationService::TITLES[$source->type]) {
            $data['presentation']['title'] = DocumentPresentationService::TITLES[$type];
        }
        if ($source->customer_snapshot && $scheduleDates === []) {
            $data['contact_mode'] = 'manual';
            $data['customer'] = $source->customer_snapshot;
        }
        $data['lines'] = $source->lines->map(fn ($line) => $line->only(['account_id', 'tax_code_id', 'description', 'quantity', 'unit_price_minor', 'discount_rate', 'uom', 'brand', 'product_id'])
            + ['custom_values' => $line->metadata['custom_values'] ?? []])->all();
        if (is_array($source->metadata['document_adjustments']['input'] ?? null)) {
            $data['accounting'] = $source->metadata['document_adjustments']['input'];
        }
        $draft = $this->create($source->company_id, array_replace($data, $scheduleDates), $userId, $source);
        $metadata = ['duplicated_from_document_id' => $source->id];
        if ($scheduleDates !== []) {
            $metadata['recurring_invoice'] = true;
        }
        $warnings = [];
        if (count($data['bank_account_ids']) !== count($source->presentation['bank_account_ids'] ?? [])
            || count($data['signatory_ids']) !== count($source->presentation['signatory_ids'] ?? [])) {
            $warnings[] = 'Unavailable bank accounts or signatories were omitted from this new draft. Review payment and signature selections.';
        }
        if ($draft->total_minor !== $source->total_minor || $draft->tax_minor !== $source->tax_minor) {
            $warnings[] = 'Current tax configuration changed the copied totals. Review VAT and totals before approval or posting.';
        }
        if ($warnings) {
            $metadata['clone_warning'] = implode(' ', $warnings);
        }
        $draft->update(['contact_id' => $source->contact_id, 'metadata' => array_merge($draft->metadata ?? [], $metadata)]);
        $this->audit->record('document.duplicated', $draft, [], ['source_id' => $source->id], [], $source->company_id, $userId);

        return $draft->fresh('lines');
    }

    public function post(BusinessDocument $document, ?int $userId = null, ?string $expectedRevision = null, array $budgetConfirmation = []): BusinessDocument
    {
        return DB::transaction(function () use ($document, $userId, $expectedRevision, $budgetConfirmation) {
            $annual = app(AnnualBudgetControl::class);
            $budgetCompany = in_array($document->type, ['bill', 'purchase_credit'], true) ? AnnualFinancialBudget::lockCompany($document->company_id) : null;
            $document = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            $approvalPolicy = app(DocumentApprovalPolicy::class);
            if (in_array($document->type, ['bill', 'purchase_credit'], true)) {
                app(ProjectPurchaseBudget::class)->lockProject($document->company_id, $document->project_id);
            }
            $independent = $approvalPolicy->requiredFor($document, lock: true);
            $revised = (int) $document->revision_number > 1;
            if ($independent) {
                abort_if(in_array($document->type, ['quote', 'proforma'], true), 422, 'Use the separate Approve action.');
                $approvalPolicy->assertReviewed($document);
                abort_unless($userId && $approvalPolicy->canPost($document, $userId), 403, 'Ask a colleague who did not prepare this revision to post it.');
            }
            if ($independent || $revised) {
                app(DocumentRevisionService::class)->assertToken($document, $expectedRevision);
            }
            if ($revised && ! $independent) {
                abort_unless(! in_array($document->type, ['quote', 'proforma'], true), 422, 'Use the separate Approve action for this revision.');
                abort_unless($document->status === 'approved' && (int) ($document->metadata['approval']['revision_number'] ?? 0) === (int) $document->revision_number, 422, 'Approve the current revision before posting.');
            }
            if (! in_array($document->status, ['draft', 'approved'], true) || (in_array($document->type, ['quote', 'proforma'], true) && $document->status !== 'draft')) {
                throw new DomainException('Only draft or approved financial documents can be posted.');
            }
            app(DocumentPresentationService::class)->freeze($document);
            if (in_array($document->type, ['quote', 'proforma'], true)) {
                $document->update(['status' => 'approved', 'posted_by' => $userId, 'posted_at' => now()]);
                $this->audit->record('document.approved', $document, ['status' => 'draft'], ['status' => 'approved'], [], $document->company_id, $userId);

                return $document;
            }
            app(PeriodLockService::class)->assertOpen($document->company_id, $document->issue_date->toDateString());
            $matcher = app(ProcurementBillMatcher::class);
            $orderLines = $document->type === 'bill' ? $matcher->postingAllocations($document) : null;
            $matched = $orderLines !== null;
            $orderAllocations = collect($orderLines ?? [])->keyBy('id');
            foreach ($orderAllocations->pluck('project_id')->filter()->unique()->sort() as $projectId) {
                app(ProjectPurchaseBudget::class)->lockProject($document->company_id, $projectId);
            }
            $sales = in_array($document->type, ['invoice', 'sales_credit'], true);
            $credit = in_array($document->type, ['sales_credit', 'purchase_credit'], true);
            if (! in_array($document->type, ['invoice', 'bill', 'sales_credit', 'purchase_credit'], true)) {
                throw new DomainException('Unsupported posting type.');
            }
            $baseTotal = Money::baseAmount($document->total_minor, $document->exchange_rate);
            $origin = null;
            $recoveryPlan = null;
            $returnAllocation = null;
            $purchaseCreditBasis = null;
            if ($credit) {
                $origin = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->source_document_id);
                $linkedStockReturn = ! $sales && $document->inventory_supplier_return_id;
                $eligible = $linkedStockReturn ? in_array($origin->status, ['posted', 'paid'], true)
                    : $origin->status === 'posted' && $document->total_minor <= $origin->balance_minor;
                if ($origin->type !== ($sales ? 'invoice' : 'bill') || ! $eligible || $document->issue_date->lt($origin->issue_date)) {
                    throw new DomainException('Credit must follow its source date and cannot exceed its outstanding source balance.');
                }
                if (! $sales) {
                    if ($origin->project_id !== $document->project_id) {
                        app(ProjectPurchaseBudget::class)->lockProject($origin->company_id, $origin->project_id);
                    }
                    if (! $document->inventory_supplier_return_id) {
                        $requested = $document->lines->map(fn ($line) => $line->only(['source_line_id', 'unit_price_minor']))->all();
                        if ($matcher->usesAllocatedCredit($origin, $requested)) {
                            $purchaseCreditBasis = $matcher->ordinaryCreditBasis($origin);
                            $projectIds = collect($requested)->map(fn ($line) => $purchaseCreditBasis[$line['source_line_id']]['allocation']->project_id ?? null)
                                ->filter()->unique()->sort();
                            foreach ($projectIds as $projectId) {
                                app(ProjectPurchaseBudget::class)->lockProject($document->company_id, $projectId);
                            }
                        } else {
                            app(InventoryBillAccounting::class)->assertCreditSupported($origin);
                        }
                    } else {
                        $returnAllocation = $matcher->linkedReturnAllocation($origin, $document->inventory_supplier_return_id);
                        if ($returnAllocation?->project_id) {
                            app(ProjectPurchaseBudget::class)->lockProject($document->company_id, $returnAllocation->project_id);
                        }
                    }
                }
                $priorCredits = BusinessDocument::where('company_id', $origin->company_id)->where('source_document_id', $origin->id)->where('type', $document->type)->where('status', 'posted');
                if ($document->tax_minor + (int) (clone $priorCredits)->sum('tax_minor') > $origin->tax_minor || $document->subtotal_minor + (int) (clone $priorCredits)->sum('subtotal_minor') > $origin->subtotal_minor) {
                    throw new DomainException('Source credit cannot reverse more subtotal or VAT than the source document.');
                }
                $metadata = $origin->metadata ?? [];
                $carrying = (int) ($metadata['base_balance_minor'] ?? ($metadata['base_total_minor'] ?? Money::baseAmount($origin->total_minor, $origin->exchange_rate)) - (int) $origin->allocations()->sum('base_allocated_minor'));
                if ($linkedStockReturn) {
                    $recoveryPlan = app(SupplierRecoveries::class)->creditPlan($origin, $document->total_minor);
                    $reviewedPlan = $document->metadata['supplier_recovery_plan'] ?? null;
                    if (($reviewedPlan !== null && $reviewedPlan != $recoveryPlan) || ($reviewedPlan === null && $recoveryPlan['recovery_minor'] > 0)) {
                        throw new DomainException('The payable or recovery split changed. Cancel and regenerate the credit before approval and posting.');
                    }
                    $baseTotal = SupportedMinor::sum([$recoveryPlan['base_ap_minor'], $recoveryPlan['base_recovery_minor']]);
                } else {
                    $baseTotal = Money::proportion($carrying, (int) $document->total_minor, (int) $origin->balance_minor);
                }
            }
            if ($baseTotal <= 0 && ! $credit) {
                throw new DomainException('Document rounds to zero in functional currency.');
            }
            $baseTax = Money::baseAmount($document->tax_minor, $document->exchange_rate);
            $lineVat = DocumentLineVat::applies($document);
            $lineVatCredit = $origin !== null && (DocumentLineVat::applies($origin) || $purchaseCreditBasis !== null);
            $vatService = app(DocumentLineVat::class);
            $vatPlan = [];
            if ($lineVatCredit) {
                if ($document->inventory_supplier_return_id) {
                    throw new DomainException('Use a credit linked to the original VAT lines for this bill.');
                }
                $plan = $vatService->credit($origin, $document->lines->map(fn ($line) => $line->only(['source_line_id', 'unit_price_minor']))->all(),
                    lock: true, purchaseBasis: $purchaseCreditBasis);
                foreach ($plan['lines'] as $planned) {
                    $vatPlan[$planned['source_line_id']] = $planned;
                }
                $baseTax = SupportedMinor::sum(array_map(fn ($line) => $line['metadata']['vat_posting']['base_tax_minor'], $vatPlan));
            } elseif ($returnAllocation) {
                $baseTax = app(BilledSupplierReturns::class)->allocatedCreditVat($document, $origin);
            } elseif ($origin) {
                // Apportion VAT against the original posted VAT, not independently rounded credits.
                $previous = BusinessDocument::where('company_id', $origin->company_id)->where('source_document_id', $origin->id)
                    ->where('type', $document->type)->where('status', 'posted')->get();
                $creditedTax = (int) $previous->sum('tax_minor');
                $reversedBaseTax = (int) $previous->sum(fn ($creditDocument) => (int) ($creditDocument->metadata['base_tax_minor'] ?? Money::baseAmount($creditDocument->tax_minor, $creditDocument->exchange_rate)));
                $originalBaseTax = (int) ($origin->metadata['base_tax_minor'] ?? Money::baseAmount($origin->tax_minor, $origin->exchange_rate));
                $baseTax = $origin->tax_minor > 0 ? Money::proportion($originalBaseTax, $creditedTax + $document->tax_minor, $origin->tax_minor) - $reversedBaseTax : 0;
            }
            if ($baseTax < 0 || ($purchaseCreditBasis === null && $baseTax > $baseTotal)) {
                throw new DomainException('Credit VAT rounding requires source review before posting.');
            }
            $baseSubtotal = $purchaseCreditBasis === null ? $baseTotal - $baseTax
                : SupportedMinor::sum(array_map(fn ($line) => $line['metadata']['vat_posting']['base_subtotal_minor'], $vatPlan));
            $dimensions = $returnAllocation ? ['purchase_bill_match_order_id' => $returnAllocation->id] : FinancialDimensions::recorded($origin ?? $document);
            if (! $credit && $orderAllocations->isEmpty()) {
                $classification = app(FinancialDimensions::class);
                $costOfSales = $document->type === 'bill' && Account::where('company_id', $document->company_id)
                    ->where('type', 'cost_of_sales')->whereKey($document->lines->pluck('account_id')->filter()->values()->all())->exists();
                $classification->assertRequired($document->company_id, $document->project_id, $document->cost_code_id, $costOfSales,
                    $document->type === 'bill' ? $classification->approvedPurchase($document) : null);
            }
            $account = fn (string $code) => Account::where('company_id', $document->company_id)->where('active', true)->where('code', $code)->firstOrFail();
            $control = $account($sales ? '1100' : '2000');
            $controlDebit = $sales !== $credit;
            $baseControl = $recoveryPlan['base_ap_minor'] ?? $baseTotal;
            $controlLine = ['account_id' => $control->id, 'debit_minor' => $controlDebit ? $baseControl : 0, 'credit_minor' => $controlDebit ? 0 : $baseControl, 'memo' => $document->number];
            $lines = $baseTotal > 0 ? [$controlLine] : [];
            $cumulative = $assigned = 0;
            $baseDetails = $detailSubtotals = [];
            $vatAccounts = $allocatedCreditVat = [];
            $taxCumulative = $taxAllocated = 0;
            $stockClearing = $document->type === 'bill' ? app(InventoryBillAccounting::class)->allocate($document) : [];
            foreach ($document->lines as $line) {
                $detail = $line->account_id ? $this->detailAccount($document->company_id, $document->type, $line->account_id) : $account($sales ? '4000' : '6000');
                $allocation = $orderLines[$line->id] ?? ($purchaseCreditBasis[$line->source_line_id]['allocation'] ?? null);
                if ($allocation && ! $credit) {
                    app(FinancialDimensions::class)->assertRequired($document->company_id, $allocation->project_id, $allocation->cost_code_id,
                        $detail->type === 'cost_of_sales', $allocation->approved_order_at);
                }
                $lineDimensions = $allocation ? ['purchase_bill_match_order_id' => $allocation->id] : $dimensions;
                $detailSubtotals[$detail->id] = ($detailSubtotals[$detail->id] ?? 0) + (int) $line->subtotal_minor;
                $cumulative += $line->subtotal_minor;
                $target = $document->subtotal_minor > 0 ? Money::proportion($baseSubtotal, $cumulative, (int) $document->subtotal_minor) : 0;
                $amount = $target - $assigned;
                $assigned = $target;
                if ($lineVat || $lineVatCredit) {
                    if ($lineVatCredit) {
                        $planLine = $vatPlan[$line->source_line_id];
                        $posted = $planLine['metadata']['vat_posting'];
                        if ($line->subtotal_minor !== $planLine['subtotal_minor'] || $line->tax_minor !== $planLine['tax_minor']
                            || $line->total_minor !== $planLine['total_minor'] || $detail->id !== $posted['detail_account_id']
                            || ($line->metadata['vat_posting'] ?? null) != $posted) {
                            throw new DomainException('Creditable amounts changed since this draft was saved. Cancel and prepare the credit again.');
                        }
                        $amount = $posted['base_subtotal_minor'];
                    } else {
                        $taxCumulative += $line->tax_minor;
                        $taxTarget = $document->tax_minor > 0 ? Money::proportion($baseTax, $taxCumulative, $document->tax_minor) : 0;
                        $posted = ['detail_account_id' => $detail->id, 'account_id' => $line->metadata['tax']['account_id'] ?? null,
                            'base_subtotal_minor' => $amount, 'base_tax_minor' => $taxTarget - $taxAllocated];
                        $taxAllocated = $taxTarget;
                        $line->update(['metadata' => array_replace($line->metadata ?? [], ['vat_posting' => $posted])]);
                    }
                    if ($posted['base_tax_minor'] > 0) {
                        $vatAccount = $posted['account_id'];
                        if ($purchaseCreditBasis !== null) {
                            $vat = &$allocatedCreditVat[$allocation->id][$vatAccount];
                            $vat = SupportedMinor::sum([$vat ?? 0, $posted['base_tax_minor']]);
                            unset($vat);
                        } else {
                            $vatAccounts[$vatAccount] = SupportedMinor::sum([$vatAccounts[$vatAccount] ?? 0, $posted['base_tax_minor']]);
                        }
                    }
                }
                if (isset($stockClearing[$line->id])) {
                    $clearing = $stockClearing[$line->id];
                    $accrued = $clearing['cleared_minor'];
                    $variance = SupportedMinor::difference($amount, $accrued);
                    foreach ([$clearing['receipts_account_id'] => $accrued, $clearing['variance_account_id'] => $variance] as $accountId => $value) {
                        $baseDetails[$accountId] = SupportedMinor::sum([$baseDetails[$accountId] ?? 0, $value]);
                        if ($value !== 0) {
                            $lines[] = ['account_id' => $accountId, 'debit_minor' => max($value, 0), 'credit_minor' => max(-$value, 0), 'memo' => $line->description] + $lineDimensions;
                        }
                    }

                    continue;
                }
                $baseDetails[$detail->id] = ($baseDetails[$detail->id] ?? 0) + $amount;
                if ($amount > 0) {
                    $lines[] = ['account_id' => $detail->id, 'debit_minor' => $controlDebit ? 0 : $amount, 'credit_minor' => $controlDebit ? $amount : 0, 'memo' => $line->description] + $lineDimensions;
                }
            }
            $stockReturnValuation = null;
            if ($origin && $document->type === 'purchase_credit' && $document->inventory_supplier_return_id) {
                abort_unless($userId, 403);
                $stockReturnValuation = app(BilledSupplierReturns::class)->confirmCredit($document, $origin, User::findOrFail($userId));
                $policy = InventoryAccountingPolicy::forCompany($document->company_id, lock: true);
                $carryingStock = -InventoryCostLedger::carryingValue(DB::table('inventory_valuations')->where('id', $stockReturnValuation)->first());
                $variance = SupportedMinor::difference($baseSubtotal, $carryingStock);
                $lines = $baseControl > 0 ? [$controlLine] : [];
                if ($recoveryPlan['recovery_minor'] > 0) {
                    $recoveryLine = app(SupplierRecoveries::class)->recognize($document, $recoveryPlan, $userId);
                    if ($recoveryLine['debit_minor'] > 0) {
                        $lines[] = $recoveryLine + $dimensions;
                    }
                }
                $baseDetails = [];
                foreach ([$policy->inventory_account_id => $carryingStock, $policy->variance_account_id => $variance] as $id => $amount) {
                    if ($amount !== 0) {
                        $lines[] = ['account_id' => $id, 'debit_minor' => max(-$amount, 0), 'credit_minor' => max($amount, 0),
                            'memo' => 'Supplier stock credit'] + $dimensions;
                        $baseDetails[$id] = $amount;
                    }
                }
            } elseif ($origin && ! $lineVatCredit) {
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
                        $lines[] = ['account_id' => (int) $accountId, 'debit_minor' => $sales ? $amount : 0, 'credit_minor' => $sales ? 0 : $amount, 'memo' => 'Source account reversal'] + $dimensions;
                    }
                }
            }
            if ($origin && ! $stockReturnValuation) {
                $rounding = SupportedMinor::sum([...array_values($baseDetails), $baseTax, -$baseTotal]);
                if ($rounding !== 0) {
                    $debit = $sales ? $rounding < 0 : $rounding > 0;
                    $lines[] = ['account_id' => $account('6900')->id, 'debit_minor' => $debit ? abs($rounding) : 0, 'credit_minor' => $debit ? 0 : abs($rounding), 'memo' => 'Source credit carrying value rounding'];
                }
            }
            $contracts = app(ContractAccounting::class);
            $contractBilling = $sales ? $contracts->billing($document, $origin, $baseSubtotal, $userId) : null;
            if ($contractBilling) {
                $lines = [$controlLine];
                foreach ($contracts->controls($contractBilling, $contracts->policy($document->company_id)) as $line) {
                    $lines[] = $line + $dimensions;
                }
            }
            if ($purchaseCreditBasis !== null) {
                foreach ($allocatedCreditVat as $allocationId => $taxes) {
                    foreach ($vatService->journalLines($document, $taxes, false, false) as $vatLine) {
                        $lines[] = $vatLine + ['purchase_bill_match_order_id' => $allocationId];
                    }
                }
            } elseif ($lineVat || $lineVatCredit) {
                array_push($lines, ...$vatService->journalLines($document, $vatAccounts, ! $controlDebit, $sales));
            } elseif ($orderAllocations->isNotEmpty()) {
                foreach ($orderAllocations as $allocation) {
                    if ($allocation->base_tax_minor > 0) {
                        $lines[] = ['account_id' => $account('1150')->id, 'debit_minor' => $allocation->base_tax_minor, 'memo' => 'Input VAT',
                            'purchase_bill_match_order_id' => $allocation->id];
                    }
                }
            } elseif ($baseTax > 0) {
                $lines[] = ['account_id' => $account($sales ? '2100' : '1150')->id, 'debit_minor' => $controlDebit ? 0 : $baseTax, 'credit_minor' => $controlDebit ? $baseTax : 0, 'memo' => $sales ? 'Output VAT' : 'Input VAT']
                    + ($returnAllocation ? $dimensions : []);
            }
            if ($lines) {
                if ($document->type === 'bill' && ! $matched) {
                    $annual->authorizePosting($budgetCompany, $document, $document->issue_date->toDateString(), $lines, $userId,
                        (bool) ($budgetConfirmation['budget_acknowledged'] ?? false), $budgetConfirmation['budget_reason'] ?? null);
                }
                if ($document->type === 'purchase_credit' && $origin) {
                    app(ContractFulfilment::class)->assertSourceBillCredit($origin->company_id, $origin->id, $document->issue_date->toDateString(), $lines);
                }
                $journal = $this->journals->post($document->company_id, $document->issue_date->toDateString(), 'Post '.$document->type.' '.$document->number, $lines, 'business_document', $document->id, $userId, ['currency' => $document->currency, 'exchange_rate' => (string) $document->exchange_rate]);
                if ($contractBilling) {
                    $contracts->completeBilling($contractBilling, $journal->id);
                }
                if ($stockReturnValuation) {
                    DB::table('inventory_valuations')->where('id', $stockReturnValuation)->update(['journal_entry_id' => $journal->id, 'offset_account_id' => $control->id]);
                }
            }
            $document->update(['status' => 'posted', 'posted_by' => $userId, 'posted_at' => now(), 'balance_minor' => $credit ? 0 : $document->total_minor, 'metadata' => array_merge($document->metadata ?? [], ['ledger_effect' => $lines ? 'posted_journal' : 'zero_functional_value', 'base_total_minor' => $baseTotal, 'base_tax_minor' => $baseTax, 'base_details' => $baseDetails, 'detail_subtotals' => $detailSubtotals, 'base_balance_minor' => $credit ? 0 : $baseTotal], $contractBilling ? ['contract_billing' => true] : [])]
                + ($returnAllocation ? Arr::only((array) $returnAllocation, ['project_id', ...FinancialDimensions::FIELDS])
                    : ($origin ? $origin->only(['project_id', ...FinancialDimensions::FIELDS]) : [])));
            if ($contractBilling && $document->type === 'invoice') {
                app(ContractAdvances::class)->postReserved($document, $contractBilling);
            }
            if ($origin) {
                $remaining = $origin->balance_minor - ($recoveryPlan['ap_minor'] ?? $document->total_minor);
                $origin->update(['balance_minor' => $remaining, 'status' => $remaining === 0 ? 'paid' : 'posted', 'metadata' => array_merge($origin->metadata ?? [], ['base_balance_minor' => $carrying - $baseControl])]);
            }
            $this->audit->record('document.posted', $document, [], ['status' => 'posted'], [], $document->company_id, $userId);
            app(IntegrationWebhooks::class)->invoicePosted($document);

            return $document->fresh('lines');
        }, in_array($document->type, ['invoice', 'bill', 'sales_credit', 'purchase_credit'], true) ? 3 : 1);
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

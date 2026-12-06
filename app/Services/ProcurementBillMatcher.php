<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PurchaseBillMatch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptLine;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProcurementBillMatcher
{
    public function __construct(private ProcurementService $procurement, private AuditService $audit) {}

    public function createBill(Company $company, User $actor, PurchaseOrder $order, array $data): BusinessDocument
    {
        abort_unless($order->company_id === $company->id, 404);

        return $this->createForOrders($company, $actor, [$order->id], $data);
    }

    public function createForOrders(Company $company, User $actor, array $orderIds, array $data): BusinessDocument
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.match') && $actor->hasPermission($company->id, 'documents.create'), 403);
        if ($orderIds === [] || count($orderIds) > 100 || count(array_unique($orderIds)) !== count($orderIds)
            || $data['lines'] === [] || count($data['lines']) > 100
            || count(array_unique(array_column($data['lines'], 'receipt_line_id'))) !== count($data['lines'])) {
            throw new DomainException('Choose at least one order and list each matched receipt line once.');
        }

        return DB::transaction(function () use ($company, $actor, $orderIds, $data) {
            AnnualFinancialBudget::lockCompany($company->id);
            app(PeriodLockService::class)->assertOpen($company->id, $data['posting_date']);
            $orders = PurchaseOrder::where('company_id', $company->id)->whereKey($orderIds)->orderBy('id')->lockForUpdate()
                ->with('requisition.lines')->get()->keyBy('id');
            abort_unless($orders->count() === count($orderIds), 404);
            $primary = $orders->first();
            $request = $primary->requisition;
            $supplierId = (int) $request->supplier_id;
            Contact::where('company_id', $company->id)->lockForUpdate()->findOrFail($supplierId);
            if ($data['posting_date'] < $data['supplier_invoice_date']
                || $data['posting_date'] > $company->localNow()->toDateString()) {
                throw new DomainException('Use an approved order and a bill date on or after the supplier invoice date through today.');
            }
            $scopeFields = ['project_id', ...FinancialDimensions::FIELDS];
            $scopes = [];
            $requested = $owners = $alreadyMatched = [];
            foreach ($orders as $order) {
                $terms = $order->requisition;
                if ($terms->status !== 'approved' || $terms->supplier_id !== $supplierId || $terms->currency !== $request->currency) {
                    throw new DomainException('Use approved orders from the same supplier in the invoice currency.');
                }
                $scopes[$order->id] = $terms->only($scopeFields);
                $alreadyMatched += $this->matchedQuantities($order, lock: true);
                foreach ($terms->lines as $line) {
                    $requested[$line->id] = $line;
                    $owners[$line->id] = $order->id;
                }
            }
            $reference = trim($data['invoice_reference']);
            $key = ProcurementService::referenceKey($reference);
            if (PurchaseBillMatch::where('company_id', $company->id)->where('supplier_id', $supplierId)
                ->where('active_invoice_key', $key)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This supplier invoice has already been matched.');
            }
            // Read the current rows even when this transaction already has a snapshot.
            if (BusinessDocument::where('company_id', $company->id)->where('contact_id', $supplierId)
                ->where('type', 'bill')->where('status', '!=', 'cancelled')
                ->whereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower($reference)])->lockForUpdate()->first(['id'])) {
                throw new DomainException('This supplier invoice reference is already used by an existing bill.');
            }
            $received = $this->receiptRows($company->id)->whereIn('purchase_receipts.purchase_order_id', $orderIds)
                ->whereIn('purchase_receipt_lines.id', array_column($data['lines'], 'receipt_line_id'))->lockForUpdate()->get()->keyBy('id');
            $quantities = $billReceipts = [];
            foreach ($data['lines'] as $input) {
                $line = $received->get($input['receipt_line_id']);
                $units = $this->procurement->quantity($input['quantity']);
                if (! $line || $units > $line->confirmedUnits() - ($alreadyMatched[$line->id] ?? 0)
                    || ($owners[$line->purchase_request_line_id] ?? null) !== $line->purchase_order_id) {
                    throw new DomainException('Choose received quantities that have not already been matched.');
                }
                abort_if(! $line->received_by || (int) $line->received_by === $actor->id, 403, 'A different user must match the delivery to a bill.');
                if ($line->received_on > $data['posting_date']) {
                    throw new DomainException('The bill posting date cannot precede any matched delivery date.');
                }
                $lineId = $line->purchase_request_line_id;
                if (Money::fromDecimal($input['unit_price']) !== $requested[$lineId]->unit_price_minor) {
                    throw new DomainException('The supplier invoice unit price differs from the approved order price.');
                }
                $quantities[$lineId] = SupportedMinor::sum([$quantities[$lineId] ?? 0, $units]);
                $billReceipts[] = ['purchase_receipt_line_id' => $line->id, 'quantity_units' => $units];
            }
            ksort($quantities);
            $billLines = $expected = $lineOrders = [];
            foreach ($quantities as $lineId => $units) {
                $line = $requested[$lineId];
                $lineOrders[] = $owners[$lineId];
                $quantity = Money::toDecimal($units, 4);
                $net = Money::multiply($line->unit_price_minor, $quantity);
                if ($net <= 0) {
                    throw new DomainException('A matched invoice line rounds to zero. Combine the delivered quantities for this item.');
                }
                $billLines[] = ['description' => $line->description, 'uom' => $line->uom, 'quantity' => $quantity,
                    'unit_price_minor' => $line->unit_price_minor, 'tax_code_id' => $line->tax_code_id, 'account_id' => $line->account_id];
                $expected[] = [$net, Money::multiply($net, $line->tax_rate), $line->tax_rate];
            }
            if (count(array_unique($lineOrders)) !== count($orders)) {
                throw new DomainException('Match at least one confirmed receipt line from each selected order.');
            }
            $headerScope = $scopes[$primary->id];
            foreach ($scopes as $scope) {
                foreach ($scopeFields as $field) {
                    if ($headerScope[$field] !== $scope[$field]) {
                        $headerScope[$field] = null;
                    }
                }
            }
            Money::assertCurrencyRate($company->base_currency, $request->currency, $data['exchange_rate']);
            $bill = app(DocumentService::class)->create($company->id, [
                'type' => 'bill', 'issue_date' => $data['posting_date'], 'currency' => $request->currency, 'exchange_rate' => $data['exchange_rate'],
                'contact_mode' => 'existing', 'contact_id' => $supplierId, 'reference' => $reference, 'lines' => $billLines,
                'notes' => (count($orders) === 1 ? 'Purchase order ' : 'Purchase orders ').$orders->pluck('number')->implode(', '),
            ] + $headerScope, $actor->id, $request);
            foreach ($bill->lines as $index => $line) {
                $taxRate = $line->metadata['tax']['rate'] ?? '0.000000';
                if ([$line->subtotal_minor, $line->tax_minor, $taxRate] !== $expected[$index]) {
                    throw new DomainException('The applicable tax changed from the approved order. Review the purchase terms before creating a bill.');
                }
            }
            if (Money::fromDecimal($data['invoice_total']) !== $bill->total_minor || Money::fromDecimal($data['invoice_tax']) !== $bill->tax_minor) {
                throw new DomainException('The supplier invoice gross amount or VAT differs from the match calculated from the order and deliveries.');
            }
            $totals = self::orderAmounts($bill->only(['subtotal_minor', 'tax_minor', 'total_minor', 'exchange_rate']),
                $bill->lines->map(fn ($line) => $line->only(['subtotal_minor', 'tax_minor', 'total_minor']))->all(), $lineOrders);
            foreach ($orders as $order) {
                $this->assertOrderLimit($order, $totals[$order->id]);
            }
            $match = PurchaseBillMatch::create(['company_id' => $company->id, 'purchase_order_id' => $primary->id, 'business_document_id' => $bill->id,
                'supplier_id' => $supplierId, 'invoice_reference' => $reference, 'active_invoice_key' => $key, 'supplier_invoice_date' => $data['supplier_invoice_date'],
                'gross_minor' => $bill->total_minor, 'base_gross_minor' => Money::baseAmount($bill->total_minor, $bill->exchange_rate),
                'terms_digest' => $this->digest($bill), 'matched_by' => $actor->id]);
            DB::table('purchase_bill_match_lines')->insert(array_map(fn ($line) => $line + [
                'purchase_bill_match_id' => $match->id, 'created_at' => now(), 'updated_at' => now(),
            ], $billReceipts));
            if (count($orders) > 1) {
                $allocations = [];
                foreach ($orders as $order) {
                    $allocations[] = ['company_id' => $company->id, 'purchase_bill_match_id' => $match->id, 'purchase_order_id' => $order->id]
                        + $scopes[$order->id] + $totals[$order->id];
                }
                DB::table('purchase_bill_match_orders')->insert($allocations);
            }
            $bill->update(['metadata' => ($bill->metadata ?? []) + ['procurement_reference' => $primary->number]]);
            $this->audit->record('procurement.bill_matched', $bill, after: ['order' => $primary->number, 'gross_minor' => $bill->total_minor],
                meta: ['orders' => $orders->pluck('number')->values()->all(), 'receipt_lines' => $billReceipts], companyId: $company->id, userId: $actor->id);

            return $bill;
        }, 3);
    }

    public static function orderAmounts(array $bill, array $lines, array $lineOrders): array
    {
        $totals = [];
        foreach (self::lineAmounts($bill, $lines) as $index => $amounts) {
            $order = $lineOrders[$index];
            foreach ($amounts as $field => $value) {
                $totals[$order][$field] = SupportedMinor::sum([$totals[$order][$field] ?? 0, $value]);
            }
        }

        return $totals;
    }

    public static function lineAmounts(array $bill, array $lines): array
    {
        $baseTax = Money::baseAmount($bill['tax_minor'], $bill['exchange_rate']);
        $baseNet = Money::baseAmount($bill['total_minor'], $bill['exchange_rate']) - $baseTax;
        $net = $tax = $priorNet = $priorTax = 0;
        $totals = [];
        foreach ($lines as $index => $line) {
            $net = SupportedMinor::sum([$net, $line['subtotal_minor']]);
            $tax = SupportedMinor::sum([$tax, $line['tax_minor']]);
            $allocatedNet = Money::proportion($baseNet, $net, $bill['subtotal_minor']);
            $allocatedTax = $bill['tax_minor'] > 0 ? Money::proportion($baseTax, $tax, $bill['tax_minor']) : 0;
            $totals[$index] = ['gross_minor' => $line['total_minor'], 'tax_minor' => $line['tax_minor'],
                'base_gross_minor' => $allocatedNet - $priorNet + $allocatedTax - $priorTax, 'base_tax_minor' => $allocatedTax - $priorTax];
            $priorNet = $allocatedNet;
            $priorTax = $allocatedTax;
        }

        return $totals;
    }

    private function assertOrderLimit(PurchaseOrder $order, array $incoming): void
    {
        $committed = PurchaseBillMatch::forOrder($order)->whereNotNull('active_invoice_key')
            ->leftJoin('purchase_bill_match_orders as allocation', fn ($join) => $join
                ->on('allocation.purchase_bill_match_id', '=', 'purchase_bill_matches.id')
                ->on('allocation.company_id', '=', 'purchase_bill_matches.company_id')->where('allocation.purchase_order_id', $order->id))
            ->selectRaw('COALESCE(SUM(COALESCE(allocation.gross_minor, purchase_bill_matches.gross_minor)), 0) AS gross,
                COALESCE(SUM(COALESCE(allocation.base_gross_minor, purchase_bill_matches.base_gross_minor)), 0) AS base_gross')->lockForUpdate()->first();
        $released = $this->creditedOrderAmounts($order);
        if (SupportedMinor::sum([$committed->gross, $incoming['gross_minor'], -$released['gross']]) > $order->requisition->total_minor) {
            throw new DomainException('Matched invoices exceed the approved gross order amount. Review the allocation and rounding.');
        }
        if ($incoming['base_gross_minor'] <= 0
            || SupportedMinor::sum([$committed->base_gross, $incoming['base_gross_minor'], -$released['base']]) > $order->requisition->review_limit_minor) {
            throw new DomainException('The matched invoices at their accounting rates exceed the approver’s functional-currency limit.');
        }
    }

    /** Null means unmatched. Legacy matches have no per-line allocations. */
    public function postingAllocations(BusinessDocument $bill): ?array
    {
        $number = trim($bill->reference ?? '');
        if ($number !== '' && $bill->contact_id !== null) {
            Contact::where('company_id', $bill->company_id)->lockForUpdate()->findOrFail($bill->contact_id);
            $conflict = PurchaseBillMatch::where('company_id', $bill->company_id)->where('supplier_id', $bill->contact_id)
                ->where('active_invoice_key', ProcurementService::referenceKey($number))->where('business_document_id', '!=', $bill->id)
                ->lockForUpdate()->first(['id']);
            if ($conflict) {
                throw new DomainException('A procurement bill already claims this supplier invoice reference.');
            }
        }
        $match = PurchaseBillMatch::where('company_id', $bill->company_id)->where('business_document_id', $bill->id)->first();
        if (! $match) {
            if ($this->procurement->matchingRequired($bill->company_id, lock: true) || isset($bill->metadata['procurement_reference'])) {
                throw new DomainException('This bill requires a purchase order, confirmed delivery and matching supplier invoice before it can post.');
            }

            return null;
        }
        $allocations = $this->lockClaimOrders($match);
        $match->refresh();
        if (! $match->active_invoice_key || ! hash_equals($match->terms_digest, $this->digest($bill))) {
            throw new DomainException('The bill terms differ from the reviewed purchase match. Cancel this draft and match the correct supplier invoice.');
        }
        if ($allocations->isEmpty()) {
            return [];
        }
        $orders = $this->matchedLines($match)->pluck('receipt.purchase_order_id')->all();
        $billLines = $bill->lines;
        if ($billLines->count() !== count($orders) || $allocations->count() < 2 || DocumentLineVat::applies($bill)) {
            throw new DomainException('The invoice lines and VAT must match their reviewed purchase allocations.');
        }
        $split = self::orderAmounts($bill->only(['subtotal_minor', 'tax_minor', 'total_minor', 'exchange_rate']),
            $billLines->map(fn ($line) => $line->only(['subtotal_minor', 'tax_minor', 'total_minor']))->all(), $orders);
        $scopes = $allocations->keyBy('purchase_order_id');
        if ($scopes->count() !== count($split)) {
            throw new DomainException('The invoice allocations no longer cover all matched receipt orders.');
        }
        $result = [];
        foreach ($billLines as $index => $line) {
            $allocation = $scopes->get($orders[$index]);
            if (! $allocation || array_intersect_key((array) $allocation, $split[$orders[$index]]) != $split[$orders[$index]]) {
                throw new DomainException('The invoice amounts no longer reconcile to their recorded order allocations.');
            }
            $result[$line->id] = $allocation;
        }

        return $result;
    }

    private function matchedLines(PurchaseBillMatch $match): \Illuminate\Database\Query\Builder
    {
        return DB::table('purchase_bill_match_lines as claim')
            ->join('purchase_receipt_lines as delivered', 'delivered.id', '=', 'claim.purchase_receipt_line_id')
            ->join('purchase_receipts as receipt', 'receipt.id', '=', 'delivered.purchase_receipt_id')
            ->where('claim.purchase_bill_match_id', $match->id)->where('receipt.company_id', $match->company_id)
            ->select('delivered.purchase_request_line_id', 'receipt.purchase_order_id')->distinct()
            ->orderBy('delivered.purchase_request_line_id');
    }

    /** A null request asks which mode the operator form should offer. */
    public function usesAllocatedCredit(BusinessDocument $source, ?array $requested = null): bool
    {
        if ($source->type !== 'bill') {
            return false;
        }
        $allocations = $this->billOrderAllocations($source->company_id, $source->id)->get();
        if ($allocations->isEmpty()) {
            return false;
        }
        $header = $source->only(['project_id', ...FinancialDimensions::FIELDS]);
        $mixed = $allocations->contains(fn ($allocation) => array_intersect_key((array) $allocation, $header) != $header);
        $prior = BusinessDocument::where('company_id', $source->company_id)->where('source_document_id', $source->id)
            ->where('type', 'purchase_credit')->where('status', 'posted')->whereNull('inventory_supplier_return_id');
        $selection = array_filter(array_column($requested ?? [], 'source_line_id'));
        $legacy = (clone $prior)->whereDoesntHave('lines', fn ($lines) => $lines->whereNotNull('source_line_id'))->exists();
        if ($legacy) {
            if ($selection || ($requested !== null && $mixed)) {
                throw new DomainException('This bill has earlier account-level credits. Continue using its recorded account balances.');
            }

            return false;
        }

        return $requested === null || $selection !== [] || $mixed
            || $prior->whereHas('lines', fn ($lines) => $lines->whereNotNull('source_line_id'))->exists();
    }

    public function ordinaryCreditBasis(BusinessDocument $source): array
    {
        $match = PurchaseBillMatch::where('company_id', $source->company_id)->where('business_document_id', $source->id)
            ->whereNotNull('active_invoice_key')->sole();
        $allocations = $this->billOrderAllocations($source->company_id, $source->id)
            ->join('purchase_orders as ordered', 'ordered.id', '=', 'allocation.purchase_order_id')
            ->where('ordered.company_id', $source->company_id)->addSelect('ordered.number as order_number')->get()->keyBy('purchase_order_id');
        $matched = $this->matchedLines($match)->get();
        $billLines = $source->lines;
        $amounts = self::lineAmounts($source->only(['subtotal_minor', 'tax_minor', 'total_minor', 'exchange_rate']),
            $billLines->map(fn ($line) => $line->only(['subtotal_minor', 'tax_minor', 'total_minor']))->all());
        $journal = DB::table('journal_entries')->where('company_id', $source->company_id)->where('source_type', 'business_document')
            ->where('source_id', $source->id)->where('status', 'posted')->first(['id']);
        $baseTax = SupportedMinor::sum(array_column($amounts, 'base_tax_minor'));
        $recordedVat = DB::table('journal_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('account.company_id', $source->company_id)->where('account.subtype', 'tax')->where('account.type', 'asset')
            ->where('line.journal_entry_id', $journal?->id)->where('line.memo', 'Input VAT')
            ->where('line.debit_minor', '>', 0)->where('line.credit_minor', 0)->get(['line.account_id', 'line.debit_minor']);
        if (! $journal || $allocations->count() < 2 || $matched->count() !== $billLines->count()
            || ($baseTax > 0 && $recordedVat->pluck('account_id')->unique()->count() !== 1)
            || SupportedMinor::sum($recordedVat->pluck('debit_minor')) !== $baseTax
            || ($source->metadata['base_tax_minor'] ?? null) !== $baseTax
            || ($source->metadata['base_total_minor'] ?? null) !== SupportedMinor::sum(array_column($amounts, 'base_gross_minor'))) {
            throw new DomainException('The matched source bill needs its original order, net and VAT posting evidence.');
        }

        $stock = DB::table('inventory_bill_allocations as billed_stock')
            ->join('inventory_valuations as valuation', 'valuation.id', '=', 'billed_stock.inventory_valuation_id')
            ->join('inventory_operations as movement', 'movement.id', '=', 'valuation.inventory_operation_id')
            ->join('purchase_receipt_lines as receipt', 'receipt.id', '=', 'movement.purchase_receipt_line_id')
            ->where('valuation.company_id', $source->company_id)->where('movement.company_id', $source->company_id)
            ->where('billed_stock.business_document_id', $source->id)->pluck('receipt.purchase_request_line_id')->flip();
        $basis = [];
        foreach ($billLines as $index => $line) {
            $allocation = $allocations->get($matched[$index]->purchase_order_id);
            if (! $allocation || ! $line->account_id) {
                throw new DomainException('An original bill line has no recorded order or posting account.');
            }
            $basis[$line->id] = ['allocation' => $allocation, 'requires_stock_return' => $stock->has($matched[$index]->purchase_request_line_id),
                'posting' => ['detail_account_id' => $line->account_id, 'account_id' => $recordedVat->first()?->account_id,
                    'base_subtotal_minor' => $amounts[$index]['base_gross_minor'] - $amounts[$index]['base_tax_minor'],
                    'base_tax_minor' => $amounts[$index]['base_tax_minor']]];
        }

        return $basis;
    }

    public function linkedReturnAllocation(BusinessDocument $bill, int $movementId): ?object
    {
        return $this->billOrderAllocations($bill->company_id, $bill->id)
            ->join('purchase_receipts as receipt', 'receipt.purchase_order_id', '=', 'allocation.purchase_order_id')
            ->join('purchase_receipt_lines as delivered', 'delivered.purchase_receipt_id', '=', 'receipt.id')
            ->join('inventory_operations as movement', 'movement.purchase_receipt_line_id', '=', 'delivered.id')
            ->join('purchase_bill_match_lines as claim', fn ($join) => $join
                ->on('claim.purchase_bill_match_id', '=', 'match.id')->on('claim.purchase_receipt_line_id', '=', 'delivered.id'))
            ->where('receipt.company_id', $bill->company_id)->where('movement.company_id', $bill->company_id)
            ->where('movement.id', $movementId)->first();
    }

    public function journalAllocations(int $companyId, ?string $sourceType, ?int $sourceId): array
    {
        $source = $sourceType === 'business_document' && $sourceId
            ? BusinessDocument::where('company_id', $companyId)->whereIn('status', ['draft', 'approved'])->find($sourceId) : null;

        return match ($source?->type) {
            'bill' => $this->billOrderAllocations($companyId, $source->id)->get()->keyBy('id')->all(),
            'purchase_credit' => $this->creditJournalAllocations($source),
            default => [],
        };
    }

    private function creditJournalAllocations(BusinessDocument $credit): array
    {
        $source = BusinessDocument::where('company_id', $credit->company_id)->findOrFail($credit->source_document_id);
        if ($credit->inventory_supplier_return_id) {
            $allocation = $this->linkedReturnAllocation($source, $credit->inventory_supplier_return_id);

            return $allocation ? [$allocation->id => $allocation] : [];
        }
        $basis = $this->ordinaryCreditBasis($source);
        $allocations = [];
        foreach ($credit->lines as $line) {
            $entry = $basis[$line->source_line_id] ?? null;
            if ($entry && ! $entry['requires_stock_return']) {
                $allocations[$entry['allocation']->id] = $entry['allocation'];
            }
        }

        return $allocations;
    }

    private function billOrderAllocations(int $companyId, int $billId): \Illuminate\Database\Query\Builder
    {
        return DB::table('purchase_bill_match_orders as allocation')
            ->join('purchase_bill_matches as match', 'match.id', '=', 'allocation.purchase_bill_match_id')
            ->where('allocation.company_id', $companyId)->where('match.company_id', $companyId)
            ->where('match.business_document_id', $billId)->whereNotNull('match.active_invoice_key')->select('allocation.*');
    }

    public function release(BusinessDocument $bill): void
    {
        $claim = PurchaseBillMatch::where('company_id', $bill->company_id)->where('business_document_id', $bill->id)->first();
        if ($claim && $claim->active_invoice_key) {
            $this->lockClaimOrders($claim);
            $claim->update(['active_invoice_key' => null]);
        }
    }

    public function assertConsolidatedDraftTerms(BusinessDocument $bill): void
    {
        $digest = PurchaseBillMatch::where('company_id', $bill->company_id)->where('business_document_id', $bill->id)
            ->whereExists(fn ($allocations) => $allocations->selectRaw('1')->from('purchase_bill_match_orders as allocation')
                ->whereColumn('allocation.company_id', 'purchase_bill_matches.company_id')
                ->whereColumn('allocation.purchase_bill_match_id', 'purchase_bill_matches.id'))->value('terms_digest');
        if ($digest !== null && (DocumentLineVat::applies($bill) || ! hash_equals($digest, $this->digest($bill)))) {
            throw new DomainException('Cancel this consolidated draft and match the corrected supplier invoice before changing its accounting terms.');
        }
    }

    private function lockClaimOrders(PurchaseBillMatch $claim): Collection
    {
        $allocations = DB::table('purchase_bill_match_orders')->where('company_id', $claim->company_id)
            ->where('purchase_bill_match_id', $claim->id)->orderBy('purchase_order_id')->get();
        $ids = $allocations->pluck('purchase_order_id')->all() ?: [$claim->purchase_order_id];
        $orders = PurchaseOrder::where('company_id', $claim->company_id)->whereKey($ids)
            ->orderBy('id')->lockForUpdate()->get(['id', 'created_at'])->keyBy('id');
        abort_unless($orders->count() === count($ids), 404);
        foreach ($allocations as $allocation) {
            $allocation->approved_order_at = $orders[$allocation->purchase_order_id]->created_at;
        }

        return $allocations;
    }

    public function receivedRows(PurchaseOrder $order): Builder
    {
        return $this->receiptRows($order->company_id)->where('purchase_receipts.purchase_order_id', $order->id);
    }

    private function receiptRows(int $companyId): Builder
    {
        return PurchaseReceiptLine::join('purchase_receipts', 'purchase_receipts.id', '=', 'purchase_receipt_lines.purchase_receipt_id')
            ->where('purchase_receipts.company_id', $companyId)
            ->select('purchase_receipt_lines.*', 'purchase_receipts.number', 'purchase_receipts.received_on', 'purchase_receipts.received_by',
                'purchase_receipts.purchase_order_id');
    }

    public function matchedQuantities(PurchaseOrder $order, bool $lock = false): array
    {
        $matched = DB::table('purchase_bill_match_lines')->join('purchase_bill_matches', 'purchase_bill_matches.id', '=', 'purchase_bill_match_lines.purchase_bill_match_id')
            ->join('purchase_receipt_lines as line', 'line.id', '=', 'purchase_bill_match_lines.purchase_receipt_line_id')
            ->join('purchase_receipts as receipt', 'receipt.id', '=', 'line.purchase_receipt_id')
            ->where('purchase_bill_matches.company_id', $order->company_id)->where('receipt.company_id', $order->company_id)
            ->where('receipt.purchase_order_id', $order->id)->whereNotNull('active_invoice_key')
            ->selectRaw('purchase_bill_match_lines.purchase_receipt_line_id, SUM(purchase_bill_match_lines.quantity_units) AS matched')
            ->groupBy('purchase_bill_match_lines.purchase_receipt_line_id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('matched', 'purchase_receipt_line_id')
            ->map(SupportedMinor::amount(...))->all();
        $returned = DB::table('inventory_operations as stock')->join('purchase_receipt_lines as line', 'line.id', '=', 'stock.purchase_receipt_line_id')
            ->join('purchase_receipts as receipt', 'receipt.id', '=', 'line.purchase_receipt_id')
            ->where('receipt.purchase_order_id', $order->id)->where('stock.company_id', $order->company_id)
            ->where('stock.kind', BilledSupplierReturns::KIND)->where('stock.status', 'posted')
            ->groupBy('stock.purchase_receipt_line_id')->selectRaw('stock.purchase_receipt_line_id, SUM(stock.quantity_units) AS units')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('units', 'purchase_receipt_line_id');
        foreach ($returned as $line => $units) {
            $matched[$line] = SupportedMinor::difference($matched[$line] ?? 0, $units);
        }

        return $matched;
    }

    private function creditedOrderAmounts(PurchaseOrder $order): array
    {
        $credits = DB::table('business_documents as credit')->join('purchase_bill_matches as billed', 'billed.business_document_id', '=', 'credit.source_document_id')
            ->join('inventory_operations as movement', 'movement.id', '=', 'credit.inventory_supplier_return_id')
            ->join('purchase_receipt_lines as line', 'line.id', '=', 'movement.purchase_receipt_line_id')
            ->join('purchase_receipts as receipt', 'receipt.id', '=', 'line.purchase_receipt_id')
            ->leftJoin('purchase_bill_match_orders as allocation', fn ($join) => $join->on('allocation.purchase_bill_match_id', '=', 'billed.id')
                ->on('allocation.company_id', '=', 'billed.company_id')->on('allocation.purchase_order_id', '=', 'receipt.purchase_order_id'))
            ->where('billed.company_id', $order->company_id)->where('movement.company_id', $order->company_id)
            ->where('receipt.company_id', $order->company_id)->where('receipt.purchase_order_id', $order->id)
            ->whereNotNull('billed.active_invoice_key')->where('credit.company_id', $order->company_id)->where('credit.status', 'posted')
            ->where(fn ($query) => $query->whereNotNull('allocation.id')->orWhere('billed.purchase_order_id', $order->id))
            ->groupBy('billed.id', 'billed.gross_minor', 'billed.base_gross_minor', 'allocation.gross_minor', 'allocation.base_gross_minor')
            ->selectRaw('COALESCE(allocation.gross_minor, billed.gross_minor) AS gross_minor,
                COALESCE(allocation.base_gross_minor, billed.base_gross_minor) AS base_gross_minor, SUM(credit.total_minor) AS released')->lockForUpdate()->get();

        return ['gross' => SupportedMinor::sum($credits->pluck('released')),
            'base' => SupportedMinor::sum($credits->map(fn ($row) => Money::proportion($row->base_gross_minor, $row->released, $row->gross_minor)))];
    }

    private function digest(BusinessDocument $bill): string
    {
        $lines = $bill->lines()->get()->map(fn ($line) => $line->only(['account_id', 'tax_code_id', 'description', 'uom', 'quantity', 'unit_price_minor',
            'discount_rate', 'subtotal_minor', 'tax_minor', 'total_minor']))->all();
        $header = $bill->only(['contact_id', 'project_id', 'reference', 'currency', 'subtotal_minor', 'tax_minor', 'total_minor']);
        $header['issue_date'] = $bill->issue_date->toDateString();
        $header['exchange_rate'] = $bill->exchange_rate;
        $header += FinancialDimensions::recorded($bill);

        return hash('sha256', json_encode([$header, $lines], JSON_THROW_ON_ERROR));
    }
}

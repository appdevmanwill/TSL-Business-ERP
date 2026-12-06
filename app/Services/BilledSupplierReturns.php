<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\BusinessDocumentLine;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryOperation;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class BilledSupplierReturns
{
    public const KIND = 'billed_supplier_return';

    public const AWAITING = 'awaiting_credit';

    public function __construct(private AuditService $audit) {}

    public function linkAllocation(InventoryOperation $movement, string $billNumber): void
    {
        $movement->supplier_bill_allocation_id = $this->allocationQuery($movement)
            ->where('bill.number', $billNumber)->whereIn('bill.status', ['posted', 'paid'])
            ->value('allocation.id');
        if (! $movement->supplier_bill_allocation_id) {
            throw new DomainException('Use the posted bill allocated to this warehouse receipt.');
        }
    }

    public function allocation(InventoryOperation $movement): object
    {
        $allocation = $this->allocationQuery($movement)->where('allocation.id', $movement->supplier_bill_allocation_id)
            ->first(['allocation.id', 'allocation.business_document_id', 'allocation.quantity_units', 'amount.id as valuation_id']);
        if (! $allocation) {
            throw new DomainException('The return requires a posted bill allocation from the original warehouse receipt.');
        }

        return $allocation;
    }

    public function assertEligible(InventoryOperation $movement): void
    {
        app(SupplierStockReturns::class)->lockOrder($movement);
        $allocation = $this->allocation($movement);
        $bill = BusinessDocument::where('company_id', $movement->company_id)->lockForUpdate()->findOrFail($allocation->business_document_id);
        $used = InventoryOperation::where('company_id', $movement->company_id)->where('supplier_bill_allocation_id', $allocation->id)
            ->whereIn('status', [self::AWAITING, 'posted'])->when($movement->exists, fn ($q) => $q->whereKeyNot($movement->id))
            ->selectRaw('COALESCE(SUM(quantity_units), 0) AS units')->lockForUpdate()->value('units');
        if (! in_array($bill->status, ['posted', 'paid'], true) || $movement->quantity_units > $allocation->quantity_units - $used) {
            throw new DomainException('The posted bill must have enough billed units available to return.');
        }
        $method = InventoryAccountingPolicy::forCompany($movement->company_id)?->methodFor($movement->product_id);
        if ($method === InventoryAccountingPolicy::SPECIFIC) {
            app(InventoryIdentifiedCosts::class)->issueBasis($movement, $allocation->valuation_id);
        } elseif ($method === 'fifo') {
            $remaining = DB::table('inventory_cost_lots')->where('inventory_valuation_id', $allocation->valuation_id)
                ->lockForUpdate()->value('remaining_units') ?? 0;
            $held = $this->heldLots($movement->company_id, $movement->product_id, $movement->id)[$allocation->valuation_id] ?? 0;
            if ($movement->quantity_units > $remaining - $held) {
                throw new DomainException('The original FIFO receipt lot has insufficient unreserved units for this return.');
            }
        }
    }

    public function heldLots(int $companyId, int $productId, ?int $exclude): array
    {
        return DB::table('inventory_operations as held')->join('inventory_bill_allocations as claim', 'claim.id', '=', 'held.supplier_bill_allocation_id')
            ->where('held.company_id', $companyId)->where('held.product_id', $productId)->where('held.status', self::AWAITING)
            ->where('held.kind', self::KIND)->when($exclude, fn ($q) => $q->where('held.id', '!=', $exclude))
            ->groupBy('claim.inventory_valuation_id')->selectRaw('claim.inventory_valuation_id, SUM(held.quantity_units) AS units')
            ->lockForUpdate()->pluck('units', 'inventory_valuation_id')->all();
    }

    public function heldStock(int $companyId, int $productId, int $warehouseId, ?int $exclude = null): Builder
    {
        return InventoryOperation::where('company_id', $companyId)->where('product_id', $productId)->where('warehouse_id', $warehouseId)
            ->where('kind', self::KIND)->where('status', self::AWAITING)
            ->when($exclude, fn ($query) => $query->whereKeyNot($exclude));
    }

    public function creditQuery(InventoryOperation $movement): Builder
    {
        return BusinessDocument::where('company_id', $movement->company_id)->where('inventory_supplier_return_id', $movement->id)
            ->where('type', 'purchase_credit')->whereIn('status', ['draft', 'approved', 'posted']);
    }

    public function draft(Company $company, User $actor, InventoryOperation $movement, array $data): BusinessDocument
    {
        abort_unless($actor->hasPermission($company->id, 'documents.create') && $actor->hasPermission($company->id, 'documents.view'), 403);

        return DB::transaction(function () use ($company, $actor, $movement, $data) {
            AnnualFinancialBudget::lockCompany($company->id);
            $movement = InventoryOperation::where('company_id', $company->id)->where('kind', self::KIND)->lockForUpdate()->findOrFail($movement->id);
            if ($movement->status !== self::AWAITING || $this->creditQuery($movement)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Use an approved return with no active supplier credit.');
            }
            $this->assertEligible($movement);
            $allocation = $this->allocation($movement);
            $bill = BusinessDocument::where('company_id', $company->id)->findOrFail($allocation->business_document_id);
            if ($data['issue_date'] < max($movement->movement_date->toDateString(), $bill->issue_date->toDateString())
                || $data['issue_date'] > $company->localNow()->toDateString()) {
                throw new DomainException('Date the supplier credit from the reviewed return and source bill through today.');
            }
            $referenceKey = ProcurementService::referenceKey($data['reference']);
            if (BusinessDocument::where('company_id', $company->id)->where('contact_id', $bill->contact_id)
                ->where('type', 'purchase_credit')->whereIn('status', ['draft', 'approved', 'posted'])->lockForUpdate()
                ->pluck('reference')->contains(fn ($reference) => $reference && ProcurementService::referenceKey($reference) === $referenceKey)) {
                throw new DomainException('This supplier credit reference is already in use.');
            }
            $credit = app(DocumentService::class)->create($company->id, [
                'type' => 'purchase_credit', 'source_document_id' => $bill->id, 'issue_date' => $data['issue_date'], 'due_date' => null,
                'reference' => $data['reference'], 'notes' => 'Supplier stock return '.$movement->number,
            ], $actor->id, supplierReturn: $movement);
            $plan = app(SupplierRecoveries::class)->creditPlan($bill, $credit->total_minor);
            $credit->update(['metadata' => array_merge($credit->metadata ?? [], ['supplier_recovery_plan' => $plan])]);
            $this->audit->record('inventory.supplier_credit_prepared', $movement, after: ['number' => $credit->number, 'source_bill' => $bill->number],
                companyId: $company->id, userId: $actor->id);

            return $credit;
        }, 3);
    }

    public function totals(InventoryOperation $movement, BusinessDocument $bill): array
    {
        $source = $this->billLine($movement, $bill);
        $qty = Money::fromDecimal($source->quantity, 4);
        $prior = $this->postedCreditsForLine($movement, $bill)
            ->selectRaw('COALESCE(SUM(movement.quantity_units), 0) AS units, COALESCE(SUM(credit.subtotal_minor), 0) AS net, COALESCE(SUM(credit.tax_minor), 0) AS tax')
            ->lockForUpdate()->first();
        $units = SupportedMinor::sum([$prior->units, $movement->quantity_units]);
        if ($units > $qty) {
            throw new DomainException('The supplier credit would exceed the original billed line quantity.');
        }
        $net = SupportedMinor::difference(Money::proportion($source->subtotal_minor, $units, $qty), $prior->net);
        $tax = SupportedMinor::difference(Money::proportion($source->tax_minor, $units, $qty), $prior->tax);
        $total = SupportedMinor::sum([$net, $tax]);
        if ($net < 0 || $tax < 0 || $total <= 0) {
            throw new DomainException('The credit must have a positive amount from the original billed terms.');
        }

        return ['subtotal_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $total, 'lines' => [[
            ...$source->only(['description', 'uom', 'brand', 'account_id', 'unit_price_minor', 'discount_rate', 'tax_code_id', 'metadata']),
            'quantity' => Money::toDecimal($movement->quantity_units, 4), 'subtotal_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $total,
        ]]];
    }

    public function allocatedCreditVat(BusinessDocument $credit, BusinessDocument $bill): int
    {
        $movement = InventoryOperation::where('company_id', $bill->company_id)->where('kind', self::KIND)
            ->lockForUpdate()->findOrFail($credit->inventory_supplier_return_id);
        $source = $this->billLine($movement, $bill);
        $posted = app(ProcurementBillMatcher::class)->ordinaryCreditBasis($bill)[$source->id] ?? null;
        if (! ($posted['requires_stock_return'] ?? false)) {
            throw new DomainException('The original stock line is missing its booked order and VAT basis.');
        }
        $prior = $this->postedCreditsForLine($movement, $bill)->lockForUpdate()->get(['movement.quantity_units', 'credit.metadata']);
        $units = SupportedMinor::sum([$movement->quantity_units, ...$prior->pluck('quantity_units')]);
        $originalUnits = Money::fromDecimal($source->quantity, 4);
        if ($units > $originalUnits) {
            throw new DomainException('The supplier credit would exceed the original billed line quantity.');
        }
        $reversed = SupportedMinor::sum($prior->map(function ($row) {
            $metadata = json_decode($row->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if (! isset($metadata['base_tax_minor'])) {
                throw new DomainException('An earlier stock credit is missing its recorded functional VAT amount.');
            }

            return $metadata['base_tax_minor'];
        }));

        return SupportedMinor::difference(Money::proportion($posted['posting']['base_tax_minor'], $units, $originalUnits), $reversed);
    }

    private function postedCreditsForLine(InventoryOperation $movement, BusinessDocument $bill): \Illuminate\Database\Query\Builder
    {
        return DB::table('business_documents as credit')->join('inventory_operations as movement', 'movement.id', '=', 'credit.inventory_supplier_return_id')
            ->join('purchase_receipt_lines as receipt', 'receipt.id', '=', 'movement.purchase_receipt_line_id')
            ->join('purchase_receipt_lines as current_line', 'current_line.purchase_request_line_id', '=', 'receipt.purchase_request_line_id')
            ->where('current_line.id', $movement->purchase_receipt_line_id)->where('credit.company_id', $bill->company_id)
            ->where('credit.source_document_id', $bill->id)->where('credit.status', 'posted');
    }

    public function confirmCredit(BusinessDocument $credit, BusinessDocument $bill, User $actor): int
    {
        abort_unless($actor->hasPermission($credit->company_id, 'documents.post') && $actor->hasPermission($credit->company_id, 'journals.post'), 403);
        $reviewer = (int) ($credit->metadata['approval']['user_id'] ?? 0);
        abort_unless($reviewer && $reviewer !== $credit->created_by && $actor->id !== $credit->created_by,
            403, 'A colleague must approve the supplier credit and a user other than its preparer must post it.');
        if ($credit->status !== 'approved') {
            throw new DomainException('Approve the linked supplier credit before posting it.');
        }
        $movement = InventoryOperation::where('company_id', $credit->company_id)->where('kind', self::KIND)
            ->lockForUpdate()->findOrFail($credit->inventory_supplier_return_id);
        abort_if($actor->id === $movement->prepared_by, 403, 'A different user must post the billed supplier return.');
        if ($movement->status !== self::AWAITING || $this->allocation($movement)->business_document_id !== $bill->id
            || $credit->issue_date->lt($movement->movement_date) || $credit->issue_date->toDateString() > Company::findOrFail($credit->company_id)->localNow()->toDateString()) {
            throw new DomainException('The credit must still match the approved return, source bill and posting date.');
        }
        $this->assertEligible($movement);
        $expected = $this->totals($movement, $bill);
        $line = $credit->lines()->sole();
        foreach (['subtotal_minor', 'tax_minor', 'total_minor'] as $field) {
            if ($credit->{$field} !== $expected[$field] || $line->{$field} !== $expected[$field]) {
                throw new DomainException('The source balance or credit rounding changed. Cancel the draft and prepare a fresh supplier credit.');
            }
        }
        if (Money::fromDecimal($line->quantity, 4) !== $movement->quantity_units || $line->account_id !== $expected['lines'][0]['account_id']) {
            throw new DomainException('The credit lines must match the reviewed return and source bill.');
        }

        return app(InventoryStockService::class)->completeBilledReturn($movement, $credit->issue_date->toDateString(), $actor);
    }

    private function allocationQuery(InventoryOperation $movement): \Illuminate\Database\Query\Builder
    {
        return DB::table('inventory_bill_allocations as allocation')->join('inventory_valuations as amount', 'amount.id', '=', 'allocation.inventory_valuation_id')
            ->join('business_documents as bill', 'bill.id', '=', 'allocation.business_document_id')->where('bill.company_id', $movement->company_id)
            ->where('bill.type', 'bill')->where('amount.company_id', $movement->company_id)->where('amount.product_id', $movement->product_id)
            ->where('amount.kind', 'receipt')->where('amount.inventory_operation_id', $movement->source_receipt_operation_id);
    }

    private function billLine(InventoryOperation $movement, BusinessDocument $bill): BusinessDocumentLine
    {
        $ordered = DB::table('purchase_bill_match_lines as units')->join('purchase_bill_matches as match', 'match.id', '=', 'units.purchase_bill_match_id')
            ->join('purchase_receipt_lines as receipt', 'receipt.id', '=', 'units.purchase_receipt_line_id')
            ->where('match.company_id', $bill->company_id)->where('match.business_document_id', $bill->id)->whereNotNull('match.active_invoice_key')
            ->distinct()->orderBy('receipt.purchase_request_line_id')->pluck('receipt.purchase_request_line_id')->all();
        $requestLine = DB::table('purchase_receipt_lines')->where('id', $movement->purchase_receipt_line_id)->value('purchase_request_line_id');
        $index = array_search($requestLine, $ordered, true);
        $lines = $bill->lines()->get();
        if ($index === false || $lines->count() !== count($ordered)) {
            throw new DomainException('The historical supplier bill line cannot be reconciled to the warehouse receipt.');
        }

        return $lines[$index];
    }
}

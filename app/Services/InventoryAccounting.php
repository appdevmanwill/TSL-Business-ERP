<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\AccountingPeriod;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryOperation;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class InventoryAccounting
{
    public function __construct(private InventoryCostLedger $costs, private PeriodLockService $periods, private AuditService $audit,
        private InventoryIdentifiedCosts $identified) {}

    public function validateInputs(Company $company, InventoryOperation $operation, InventoryAccountingPolicy $policy): void
    {
        if ($operation->movement_date->toDateString() < $policy->effective_on) {
            throw new DomainException('Inventory movements cannot precede the active accounting policy.');
        }
        match ($operation->kind) {
            'receipt' => $this->purchaseCost($company, $operation),
            'supplier_return' => app(SupplierStockReturns::class)->accrual($operation),
            'adjust_in' => $this->adjustmentCost($policy, $operation),
            'opening' => $operation->quantity_units === 0 ? null
                : throw new DomainException('Use a reviewed count increase with a confirmed value for stock found after cutover.'),
            default => null,
        };
    }

    public function confirmStock(Company $company, User $actor, InventoryOperation $operation, InventoryAccountingPolicy $policy): void
    {
        $date = $operation->movement_date->toDateString();
        if ($date < $policy->effective_on) {
            throw new DomainException('Inventory movements cannot precede the active accounting policy.');
        }
        if (in_array($operation->kind, InventoryStockService::WAREHOUSE_TRANSFERS, true)
            || ($operation->kind === 'opening' && $operation->quantity_units === 0)) {
            return;
        }
        abort_unless($actor->hasPermission($company->id, 'journals.post'), 403, 'A stock reviewer with journal posting permission must confirm a valued movement.');
        $this->periods->assertOpen($company->id, $date);
        $last = $this->costs->entries($company->id)->where('product_id', $operation->product_id)->orderByDesc('id')->lockForUpdate()->value('entry_date');
        if ($last && $date < $last) {
            throw new DomainException('Use a date on or after the previous valuation for this SKU.');
        }
        if ($operation->kind === 'supplier_return') {
            $this->returnToSupplier($policy, $actor, $operation, $date);

            return;
        }
        $inventory = $policy->inventory_account_id;
        $variance = $policy->variance_account_id;
        $units = $operation->quantity_units;
        $dimensions = [];
        if (in_array($operation->kind, ['issue', 'adjust_out'], true)) {
            $id = $this->costs->issue($policy, $operation->product_id, $date, $units, $operation->kind, $operation->id);
            $value = -InventoryCostLedger::carryingValue($this->costs->entries($company->id)->where('id', $id)->first());
            $debit = $operation->kind === 'issue' ? $policy->dispatched_account_id : $variance;
            $credit = $inventory;
        } else {
            [$value, $allowance, $credit, $dimensions, $returnBasis] = match ($operation->kind) {
                'receipt' => [$this->purchaseCost($company, $operation), 0, $policy->receipts_account_id, [], []],
                'return' => $this->returnCost($policy, $operation),
                'adjust_in' => [$this->adjustmentCost($policy, $operation), 0, $variance, [], []],
                default => throw new DomainException('Use a reviewed count increase with a confirmed value for stock found after cutover.'),
            };
            $id = $this->costs->receive($policy, $operation->product_id, $date, $units, $value, $operation->kind, $operation->id, $allowance,
                array_column($operation->serial_entries, 'serial_number'), $returnBasis);
            $value = SupportedMinor::difference($value, $allowance);
            $debit = $inventory;
        }
        $journal = $this->post($policy, $actor, $date, $debit, $credit, $value, 'inventory_operation', $operation->id, 'Value stock movement '.$operation->number, $dimensions);
        $this->costs->entries($company->id)->where('id', $id)->update([
            'journal_entry_id' => $journal, 'offset_account_id' => $debit === $inventory ? $credit : $debit,
        ]);
        if ($operation->kind === 'issue' && $operation->business_document_id) {
            $this->release($company, $actor, $operation, $operation->business_document_id, $policy);
        }
    }

    public function releaseDispatch(Company $company, User $actor, InventoryOperation $operation, int $invoiceId): void
    {
        abort_unless($actor->hasPermission($company->id, 'inventory.review') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $operation, $invoiceId) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $policy = InventoryAccountingPolicy::forCompany($company->id, lock: true);
            $operation = InventoryOperation::where('company_id', $company->id)->where('kind', 'issue')->where('status', 'posted')
                ->lockForUpdate()->findOrFail($operation->id);
            abort_if(! $operation->prepared_by || $operation->prepared_by === $actor->id, 403, 'A different user must recognize the dispatch cost.');
            if (! $policy || ($operation->business_document_id && $operation->business_document_id !== $invoiceId)) {
                throw new DomainException('Use the accounting policy and the confirmed sales invoice for this dispatch.');
            }
            $this->release($company, $actor, $operation, $invoiceId, $policy);
        }, 3);
    }

    private function release(Company $company, User $actor, InventoryOperation $operation, int $invoiceId, InventoryAccountingPolicy $policy): void
    {
        $valuation = $this->costs->entries($company->id)->where('inventory_operation_id', $operation->id)->where('kind', 'issue')->lockForUpdate()->first();
        $invoice = BusinessDocument::where('company_id', $company->id)->where('type', 'invoice')->whereIn('status', ['posted', 'paid'])->find($invoiceId);
        if (! $valuation || ! $invoice || DB::table('inventory_dispatch_releases')->where('inventory_valuation_id', $valuation->id)->lockForUpdate()->first()) {
            throw new DomainException('Choose a valued dispatch awaiting cost recognition and a posted sales invoice.');
        }
        app(InventoryStockService::class)->assertInvoiceQuantity($invoice, $operation);
        $invoiceDate = $invoice->issue_date->toDateString();
        $dispatchDate = $operation->movement_date->toDateString();
        $date = max($invoiceDate, $dispatchDate);
        if ($date > $company->localNow()->toDateString()) {
            throw new DomainException('The sale and dispatch dates must be through today before recognizing cost.');
        }
        if (! AccountingPeriod::where('company_id', $company->id)->where('starts_on', '<=', $invoiceDate)->where('ends_on', '>=', $date)->exists()) {
            throw new DomainException('The dispatch cannot follow the posted sale into a later accounting period.');
        }
        $this->periods->assertOpen($company->id, $date);
        $previousReturns = $this->returned($operation);
        if ($previousReturns->last_date && $date < $previousReturns->last_date) {
            throw new DomainException('Review the accounting date because dispatch units have already been returned.');
        }
        $cost = SupportedMinor::difference(-InventoryCostLedger::carryingValue($valuation), InventoryCostLedger::carryingValue($previousReturns));
        $id = DB::table('inventory_dispatch_releases')->insertGetId(['company_id' => $company->id, 'inventory_valuation_id' => $valuation->id,
            'business_document_id' => $invoice->id, 'entry_date' => $date, 'cost_minor' => $cost, 'confirmed_by' => $actor->id,
            'created_at' => now(), 'updated_at' => now()]);
        $journal = $this->post($policy, $actor, $date, $policy->cost_of_sales_account_id, $policy->dispatched_account_id, $cost,
            'inventory_dispatch_release', $id, 'Recognize dispatch cost '.$operation->number.' on '.$invoice->number, FinancialDimensions::recorded($invoice));
        if ($journal) {
            DB::table('inventory_dispatch_releases')->where('id', $id)->update(['journal_entry_id' => $journal]);
        }
        $this->audit->record('inventory.dispatch_cost_recognized', $operation, after: ['invoice' => $invoice->number, 'cost_minor' => $cost, 'entry_date' => $date],
            companyId: $company->id, userId: $actor->id);
    }

    private function purchaseCost(Company $company, InventoryOperation $operation): int
    {
        $source = DB::table('purchase_receipt_lines as lines')->join('purchase_receipts as receipts', 'receipts.id', '=', 'lines.purchase_receipt_id')
            ->join('purchase_request_lines as ordered', 'ordered.id', '=', 'lines.purchase_request_line_id')
            ->join('purchase_requests as requests', 'requests.id', '=', 'ordered.purchase_request_id')->where('receipts.company_id', $company->id)
            ->where('ordered.product_id', $operation->product_id)->where('lines.id', $operation->purchase_receipt_line_id)
            ->first(['requests.currency', 'ordered.unit_price_minor', 'receipts.received_on']);
        if (! $source || $source->received_on !== $operation->movement_date->toDateString()) {
            throw new DomainException('Use the confirmed supplier receipt date for the inventory accrual.');
        }
        $rate = $operation->receipt_exchange_rate ?? ($source->currency === $company->base_currency ? '1' : '');
        if ($rate === '') {
            throw new DomainException('Record the receipt-date exchange rate for the purchase receipt.');
        }
        Money::assertCurrencyRate($company->base_currency, $source->currency, $rate);
        $net = Money::multiply((int) $source->unit_price_minor, Money::toDecimal($operation->quantity_units, 4));

        return Money::baseAmount($net, $rate);
    }

    private function returnToSupplier(InventoryAccountingPolicy $policy, User $actor, InventoryOperation $operation, string $date): void
    {
        $accrual = app(SupplierStockReturns::class)->accrual($operation);
        $id = $this->costs->issue($policy, $operation->product_id, $date, $operation->quantity_units, 'supplier_return', $operation->id,
            $accrual['valuation_id']);
        $valuation = $this->costs->entries($policy->company_id)->where('id', $id);
        $carry = -InventoryCostLedger::carryingValue($valuation->first());
        $variance = SupportedMinor::difference($carry, $accrual['minor']);
        $lines = array_values(array_filter([
            ['account_id' => $policy->receipts_account_id, 'debit_minor' => $accrual['minor'], 'credit_minor' => 0],
            ['account_id' => $policy->inventory_account_id, 'debit_minor' => 0, 'credit_minor' => $carry],
            ['account_id' => $policy->variance_account_id, 'debit_minor' => max($variance, 0), 'credit_minor' => max(-$variance, 0)],
        ], fn ($line) => $line['debit_minor'] > 0 || $line['credit_minor'] > 0));
        $journal = $lines ? app(JournalService::class)->post($policy->company_id, $date, 'Supplier stock return '.$operation->number,
            $lines, 'inventory_operation', $operation->id, $actor->id)->id : null;
        $valuation->update(['journal_entry_id' => $journal, 'offset_account_id' => $policy->receipts_account_id,
            'receipt_relief_minor' => $accrual['minor']]);
    }

    private function adjustmentCost(InventoryAccountingPolicy $policy, InventoryOperation $operation): int
    {
        if ($operation->adjustment_cost_minor === null || $operation->adjustment_cost_minor < 0) {
            throw new DomainException('Record the reviewed carrying value for the count increase.');
        }
        if ($policy->methodFor($operation->product_id) === InventoryAccountingPolicy::SPECIFIC
            && $operation->quantity_units !== InventoryIdentifiedCosts::ONE) {
            throw new DomainException('Record each individually costed count increase with one serial and its reviewed cost.');
        }

        return $operation->adjustment_cost_minor;
    }

    private function returnCost(InventoryAccountingPolicy $policy, InventoryOperation $operation): array
    {
        $issue = InventoryOperation::where('company_id', $operation->company_id)->whereKey($operation->original_issue_id)->firstOrFail();
        $valuation = $this->costs->entries($policy->company_id)->where('inventory_operation_id', $issue->id)->where('kind', 'issue')->lockForUpdate()->first();
        if (! $valuation) {
            throw new DomainException('Use a reviewed count increase for a return from before valuation was active.');
        }
        $basis = [];
        if ($policy->methodFor($operation->product_id) === InventoryAccountingPolicy::SPECIFIC) {
            $basis = $this->identified->returnBasis($operation, $valuation->id);
            $gross = SupportedMinor::sum(array_column($basis, 'value_minor'));
            $allowance = SupportedMinor::sum(array_column($basis, 'allowance_minor'));
        } else {
            $earlier = $this->returned($issue);
            $total = SupportedMinor::sum([$earlier->units, $operation->quantity_units]);
            $net = SupportedMinor::difference(Money::proportion(-InventoryCostLedger::carryingValue($valuation), $total, $issue->quantity_units),
                InventoryCostLedger::carryingValue($earlier));
            $allowance = SupportedMinor::difference(Money::proportion(-(int) $valuation->allowance_minor, $total, $issue->quantity_units), $earlier->allowance_minor);
            $gross = SupportedMinor::sum([$net, $allowance]);
        }
        $release = DB::table('inventory_dispatch_releases')->where('inventory_valuation_id', $valuation->id)->lockForUpdate()->first();
        if ($release && $operation->movement_date->toDateString() < $release->entry_date) {
            throw new DomainException('A return after cost recognition cannot be dated before that journal.');
        }

        $invoice = $release ? BusinessDocument::where('company_id', $operation->company_id)->findOrFail($release->business_document_id) : null;

        return [$gross, $allowance, $release ? $policy->cost_of_sales_account_id : $policy->dispatched_account_id,
            $invoice ? FinancialDimensions::recorded($invoice) : [], $basis];
    }

    private function returned(InventoryOperation $issue): object
    {
        return $this->costs->entries($issue->company_id)->whereIn('inventory_operation_id', InventoryOperation::where('company_id', $issue->company_id)
            ->where('original_issue_id', $issue->id)->select('id'))->selectRaw('COALESCE(SUM(quantity_units), 0) AS units, COALESCE(SUM(value_minor), 0) AS value_minor,
                COALESCE(SUM(allowance_minor), 0) AS allowance_minor, MAX(entry_date) AS last_date')
            ->lockForUpdate()->first();
    }

    private function post(InventoryAccountingPolicy $policy, User $actor, string $date, int $debit, int $credit, int $amount, string $source, int $sourceId, string $memo, array $dimensions = []): ?int
    {
        if ($amount === 0) {
            return null;
        }

        return app(JournalService::class)->post($policy->company_id, $date, $memo,
            [['account_id' => $debit, 'debit_minor' => $amount] + $dimensions, ['account_id' => $credit, 'credit_minor' => $amount] + $dimensions],
            $source, $sourceId, $actor->id)->id;
    }
}

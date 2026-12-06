<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\InventoryAccountingPolicy;
use DomainException;
use Illuminate\Support\Facades\DB;

final class InventoryBillAccounting
{
    public function allocate(BusinessDocument $bill): array
    {
        $policy = InventoryAccountingPolicy::forCompany($bill->company_id, lock: true);
        if (! $policy) {
            return [];
        }
        $sources = DB::table('purchase_bill_match_lines as claim')->join('purchase_bill_matches as matched', 'matched.id', '=', 'claim.purchase_bill_match_id')
            ->join('purchase_receipt_lines as delivered', 'delivered.id', '=', 'claim.purchase_receipt_line_id')
            ->join('purchase_request_lines as ordered', 'ordered.id', '=', 'delivered.purchase_request_line_id')
            ->leftJoin('products as product', 'product.id', '=', 'ordered.product_id')
            ->where('matched.company_id', $bill->company_id)->where('matched.business_document_id', $bill->id)->whereNotNull('matched.active_invoice_key')
            ->orderBy('ordered.id')->orderBy('claim.purchase_receipt_line_id')->get([
                'ordered.id as order_line', 'product.track_stock', 'claim.purchase_receipt_line_id', 'claim.quantity_units',
            ])->groupBy('order_line')->values();
        if ($sources->isEmpty()) {
            return [];
        }
        $lines = $bill->lines;
        if ($sources->count() !== $lines->count()) {
            throw new DomainException('Supplier bill lines no longer reconcile to their reviewed purchase order.');
        }
        $map = [];
        foreach ($sources as $index => $group) {
            if (! $group->first()->track_stock) {
                continue;
            }
            $clear = 0;
            foreach ($group as $source) {
                $clear = SupportedMinor::sum([$clear, $this->consumeReceipt($bill, $source)]);
            }
            $map[$lines[$index]->id] = ['cleared_minor' => $clear, 'receipts_account_id' => $policy->receipts_account_id, 'variance_account_id' => $policy->variance_account_id];
        }

        return $map;
    }

    public function assertCreditSupported(BusinessDocument $bill): void
    {
        if (DB::table('inventory_bill_allocations')->where('business_document_id', $bill->id)->exists()) {
            throw new DomainException('Use a controlled stock supplier correction for this bill. An ordinary purchase credit would leave the receipt accrual and inventory records out of balance.');
        }
    }

    private function consumeReceipt(BusinessDocument $bill, object $source): int
    {
        $remaining = SupportedMinor::amount($source->quantity_units);
        $cleared = 0;
        $day = $bill->issue_date->toDateString();
        $entries = DB::table('inventory_valuations as value')->join('inventory_operations as movement', 'movement.id', '=', 'value.inventory_operation_id')
            ->where('value.company_id', $bill->company_id)->where('value.kind', 'receipt')->where('value.entry_date', '<=', $day)
            ->where('movement.purchase_receipt_line_id', $source->purchase_receipt_line_id)->orderBy('value.id')->lockForUpdate()
            ->get(['value.id', 'value.company_id', 'value.inventory_operation_id', 'value.quantity_units', 'value.value_minor']);
        $returns = app(SupplierStockReturns::class);
        foreach ($entries as $entry) {
            $used = $returns->usedAccrual($entry);
            $take = min($remaining, $entry->quantity_units - $used['units']);
            if ($take <= 0) {
                continue;
            }
            $amount = $returns->accrualShare($entry, $used, $take);
            DB::table('inventory_bill_allocations')->insert(['business_document_id' => $bill->id, 'inventory_valuation_id' => $entry->id,
                'quantity_units' => $take, 'cleared_minor' => $amount]);
            $cleared = SupportedMinor::sum([$cleared, $amount]);
            $remaining -= $take;
            if ($remaining === 0) {
                break;
            }
        }
        if ($remaining !== 0) {
            throw new DomainException('Confirm and value all matched stock quantities in Inventory before posting this supplier bill.');
        }

        return $cleared;
    }

    public function assertJournalAccounts(int $companyId, array $lines, ?string $source, ?int $sourceId, string $date): void
    {
        $policy = InventoryAccountingPolicy::forCompany($companyId, lock: true);
        if ($source === InventoryNrvReviews::SOURCE) {
            if (! $policy || ! app(InventoryNrvReviews::class)->matchesJournal($policy, $date, $lines, $sourceId)) {
                throw new DomainException('Post inventory write-downs and reversals through a reviewed net realisable value assessment.');
            }

            return;
        }
        if (! $policy) {
            return;
        }
        $protected = array_filter($lines, fn ($line) => in_array($line['account_id'],
            [$policy->inventory_account_id, $policy->receipts_account_id, $policy->dispatched_account_id], true));
        if ($protected === []) {
            return;
        }
        $validSource = match ($source) {
            'inventory_operation' => DB::table('inventory_valuations')->where('company_id', $companyId)->where('inventory_operation_id', $sourceId)->whereNull('journal_entry_id')->exists(),
            'inventory_dispatch_release' => DB::table('inventory_dispatch_releases')->where('company_id', $companyId)->where('id', $sourceId)->whereNull('journal_entry_id')->exists(),
            'business_document' => $this->matchesBillAccrual($policy, $protected, $sourceId)
                || $this->matchesBilledReturn($policy, $protected, $sourceId),
            default => false,
        };
        if (! $validSource) {
            throw new DomainException('Post to inventory control accounts through the reviewed Inventory and matched supplier bill workflows.');
        }
    }

    private function matchesBilledReturn(InventoryAccountingPolicy $policy, array $protected, ?int $creditId): bool
    {
        $movement = DB::table('business_documents as credit')->join('inventory_operations as returned', 'returned.id', '=', 'credit.inventory_supplier_return_id')
            ->join('inventory_valuations as valuation', 'valuation.inventory_operation_id', '=', 'returned.id')
            ->where('credit.company_id', $policy->company_id)->where('credit.id', $creditId)->where('credit.type', 'purchase_credit')->where('credit.status', 'approved')
            ->where('returned.company_id', $policy->company_id)->where('returned.kind', BilledSupplierReturns::KIND)->where('returned.status', 'posted')
            ->where('valuation.company_id', $policy->company_id)->where('valuation.kind', BilledSupplierReturns::KIND)->whereNull('valuation.journal_entry_id')
            ->first(['valuation.value_minor', 'valuation.allowance_minor']);
        $line = count($protected) === 1 ? reset($protected) : null;

        return $movement !== null && $line && $line['account_id'] === $policy->inventory_account_id
            && $line['debit_minor'] === 0 && $line['credit_minor'] === -InventoryCostLedger::carryingValue($movement);
    }

    private function matchesBillAccrual(InventoryAccountingPolicy $policy, array $protected, ?int $billId): bool
    {
        $approved = DB::table('inventory_bill_allocations as allocation')->join('business_documents as bill', 'bill.id', '=', 'allocation.business_document_id')
            ->where('bill.company_id', $policy->company_id)->where('bill.id', $billId)->where('bill.type', 'bill')
            ->whereIn('bill.status', ['draft', 'approved'])->selectRaw('COALESCE(SUM(allocation.cleared_minor), 0) AS approved')->value('approved');
        $liability = [];
        foreach ($protected as $line) {
            if ($line['account_id'] !== $policy->receipts_account_id || $line['credit_minor'] !== 0) {
                return false;
            }
            $liability[] = $line['debit_minor'];
        }

        return $approved > 0 && SupportedMinor::sum($liability) === SupportedMinor::amount($approved);
    }
}

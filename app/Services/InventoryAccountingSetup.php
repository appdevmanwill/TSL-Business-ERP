<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\Product;
use App\Models\PurchaseReceiptLine;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class InventoryAccountingSetup
{
    public const METHODS = ['fifo' => 'FIFO', 'weighted_average' => 'Moving weighted average'];

    public function __construct(private InventoryCostLedger $costs, private PeriodLockService $periods, private AuditService $audit) {}

    public function quantities(int $companyId): array
    {
        return DB::table('stock_movements')->where('company_id', $companyId)->whereNotNull('inventory_operation_id')
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity_units) AS units')->havingRaw('SUM(quantity_units) <> 0')
            ->orderBy('product_id')->pluck('units', 'product_id')->map(SupportedMinor::amount(...))->all();
    }

    public function balance(int $companyId, int $accountId, ?string $asOf = null): int
    {
        return SupportedMinor::amount($this->journalLines($companyId, $accountId)
            ->when($asOf !== null, fn ($query) => $query->where('journal.entry_date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(lines.debit_minor - lines.credit_minor), 0) AS balance_minor')->value('balance_minor'));
    }

    public function activate(Company $company, User $actor, array $data): InventoryAccountingPolicy
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor) && $actor->hasPermission($company->id, 'journals.post'), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if (InventoryAccountingPolicy::forCompany($company->id, lock: true)) {
                throw new DomainException('Stock accounting is already active. Preserve its posted history when changing an accounting policy.');
            }
            $day = $company->localNow()->toDateString();
            $this->periods->assertOpen($company->id, $day);
            $mapping = array_intersect_key($data, array_flip(InventoryAccountingPolicy::ACCOUNTS));
            $recoveryAccount = app(SupplierRecoveries::class)->policy($company->id)?->account_id;
            if ($recoveryAccount && in_array((int) $recoveryAccount, array_map('intval', $mapping), true)) {
                throw new DomainException('Use separate inventory and supplier recovery control accounts.');
            }
            $accounts = Account::where('company_id', $company->id)->where('active', true)->whereKey(array_values($mapping))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($accounts->count() !== count(InventoryAccountingPolicy::ACCOUNTS)
                || $accounts[$mapping['inventory_account_id']]->subtype !== 'inventory'
                || $accounts[$mapping['inventory_account_id']]->type !== 'asset'
                || $accounts[$mapping['receipts_account_id']]->type !== 'liability'
                || in_array($accounts[$mapping['receipts_account_id']]->subtype, ['payable', 'tax', 'deposit'], true)
                || $accounts[$mapping['dispatched_account_id']]->type !== 'asset'
                || in_array($accounts[$mapping['dispatched_account_id']]->subtype, ['inventory', 'receivable', 'tax', 'cash', 'bank', 'fixed_asset'], true)
                || $accounts[$mapping['cost_of_sales_account_id']]->type !== 'cost_of_sales'
                || ! in_array($accounts[$mapping['variance_account_id']]->type, ['expense', 'cost_of_sales'], true)) {
                throw new DomainException('Select five different active accounts for inventory, receipt accruals, goods awaiting sale, cost of sales and inventory variances.');
            }
            $this->assertCutoverSources($company->id);
            if (! isset(self::METHODS[$data['method']])) {
                throw new DomainException('Choose the approved inventory cost formula.');
            }
            $batches = collect($data['opening_lines'] ?? [])->sortBy('received_on')->values();
            $selected = array_map('intval', $data['identified_products'] ?? []);
            $identified = Product::where('company_id', $company->id)->whereKey($selected)->where('active', true)
                ->where('track_stock', true)->where('track_serials', true)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($identified->count() !== count($selected)) {
                throw new DomainException('Choose distinct active serial-tracked stock items for individual costing.');
            }
            $confirmedSerials = DB::table('inventory_serials')->where('company_id', $company->id)->whereIn('product_id', $selected)
                ->whereNotNull('warehouse_id')->lockForUpdate()->get()->groupBy('product_id');
            $openingSerials = [];
            $openingUnits = [];
            $openingValue = 0;
            foreach ($batches as $batch) {
                $productId = (int) $batch['product_id'];
                $units = Money::fromDecimal($batch['quantity'], 4);
                if ($units <= 0 || $batch['received_on'] > $day) {
                    throw new DomainException('Opening lots require a positive quantity and an acquisition date through today.');
                }
                $serial = trim((string) ($batch['serial_number'] ?? ''));
                if ($identified->has($productId)) {
                    $key = InventoryIdentifiedCosts::serialKey($serial);
                    $owned = $confirmedSerials->get($productId, collect())->firstWhere('serial_key', $key);
                    if (! $owned || $units !== InventoryIdentifiedCosts::ONE || isset($openingSerials[$productId][$key])) {
                        throw new DomainException('Record one opening cost for each distinct confirmed serial on individually costed stock.');
                    }
                    $openingSerials[$productId][$key] = $owned->serial_number;
                } elseif ($serial !== '') {
                    throw new DomainException('Choose individual costing before assigning opening costs to specific serials.');
                }
                $openingUnits[$productId] = SupportedMinor::sum([$openingUnits[$productId] ?? 0, $units]);
                $openingValue = SupportedMinor::sum([$openingValue, Money::fromDecimal($batch['amount'])]);
            }
            $confirmedUnits = $this->quantities($company->id);
            ksort($openingUnits);
            if ($openingUnits !== $confirmedUnits) {
                throw new DomainException('The opening lots must equal every confirmed SKU quantity on hand.');
            }
            if ($openingValue !== $this->balance($company->id, (int) $mapping['inventory_account_id'], $day)) {
                throw new DomainException('Opening stock value must equal the posted inventory control account balance.');
            }
            foreach (['receipts_account_id', 'dispatched_account_id'] as $account) {
                if ($this->balance($company->id, (int) $mapping[$account], $day) !== 0) {
                    throw new DomainException('Goods-received and goods-awaiting-sale accounts must start at zero.');
                }
            }
            foreach (['inventory_account_id', 'receipts_account_id', 'dispatched_account_id'] as $account) {
                if ($this->journalLines($company->id, (int) $mapping[$account])->where('journal.entry_date', '>', $day)->exists()) {
                    throw new DomainException('Resolve future-dated inventory control postings before activating stock accounting.');
                }
            }
            $policy = InventoryAccountingPolicy::create($mapping + ['company_id' => $company->id, 'method' => $data['method'],
                'effective_on' => $day, 'reference' => $data['reference'], 'activated_by' => $actor->id]);
            foreach ($identified as $product) {
                $product->forceFill(['specific_costing' => true])->save();
            }
            foreach ($batches as $batch) {
                $productId = (int) $batch['product_id'];
                $serials = $identified->has($productId)
                    ? [$openingSerials[$productId][InventoryIdentifiedCosts::serialKey($batch['serial_number'])]] : [];
                $this->costs->receive($policy, $productId, $day, Money::fromDecimal($batch['quantity'], 4),
                    Money::fromDecimal($batch['amount']), 'opening', serials: $serials);
            }
            $this->audit->record('inventory.accounting_activated', $policy, after: $policy->only([
                ...InventoryAccountingPolicy::ACCOUNTS, 'method', 'effective_on', 'reference',
            ]), meta: ['opening_value_minor' => $openingValue, 'opening_lots' => $batches->all(), 'identified_products' => $selected],
                companyId: $company->id, userId: $actor->id);

            return $policy;
        }, 3);
    }

    public function identifyProduct(Company $company, User $actor, string $sku, string $reference): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor) && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $sku, $reference) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $policy = InventoryAccountingPolicy::forCompany($company->id, lock: true);
            $product = Product::where('company_id', $company->id)->where('sku', $sku)->where('active', true)
                ->where('track_stock', true)->where('track_serials', true)->lockForUpdate()->first();
            if (! $policy || ! $product) {
                throw new DomainException('Activate stock accounting and choose an active serial-tracked SKU in this company.');
            }
            if ($product->specific_costing) {
                return;
            }
            if ($this->costs->entries($company->id)->where('product_id', $product->id)->exists()
                || app(InventoryStockService::class)->balances($company->id, $product->id)->sum('quantity_units') != 0) {
                throw new DomainException('Choose a SKU before its first valuation. Existing valued stock needs a reconciled cutover.');
            }
            $product->forceFill(['specific_costing' => true])->save();
            $this->audit->record('inventory.individual_costing_enabled', $product, after: ['specific_costing' => true],
                meta: ['reference' => $reference], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function assertCutoverSources(int $companyId): void
    {
        $legacy = DB::table('stock_movements as legacy')->where('legacy.company_id', $companyId)->whereNull('legacy.inventory_operation_id')
            ->whereNotExists(fn ($query) => $query->from('stock_movements as reconciled')->selectRaw('1')
                ->whereColumn('reconciled.company_id', 'legacy.company_id')->whereColumn('reconciled.product_id', 'legacy.product_id')
                ->whereColumn('reconciled.warehouse_id', 'legacy.warehouse_id')->whereNotNull('reconciled.inventory_operation_id'));
        if ($legacy->exists()) {
            throw new DomainException('Confirm reconciled opening counts for the legacy warehouse stock first.');
        }
        $warehouse = app(InventoryStockService::class)->receiptClaims($companyId)
            ->groupBy('purchase_receipt_line_id')->selectRaw('purchase_receipt_line_id, '.InventoryStockService::NET_RECEIPT_UNITS.' AS units');
        $billed = DB::table('purchase_bill_match_lines as allocation')->join('purchase_bill_matches as matched', 'matched.id', '=', 'allocation.purchase_bill_match_id')
            ->join('business_documents as bill', 'bill.id', '=', 'matched.business_document_id')->where('matched.company_id', $companyId)
            ->whereIn('bill.status', ['posted', 'paid'])->groupBy('allocation.purchase_receipt_line_id')
            ->selectRaw('allocation.purchase_receipt_line_id, SUM(allocation.quantity_units) AS units');
        $confirmed = PurchaseReceiptLine::confirmedQuantityExpression('lines');
        $open = DB::table('purchase_receipt_lines as lines')->join('purchase_receipts as receipts', 'receipts.id', '=', 'lines.purchase_receipt_id')
            ->join('purchase_request_lines as requested', 'requested.id', '=', 'lines.purchase_request_line_id')
            ->join('products as products', 'products.id', '=', 'requested.product_id')
            ->leftJoinSub($warehouse, 'warehouse', 'warehouse.purchase_receipt_line_id', '=', 'lines.id')
            ->leftJoinSub($billed, 'billed', 'billed.purchase_receipt_line_id', '=', 'lines.id')
            ->where('receipts.company_id', $companyId)->where('products.company_id', $companyId)->where('products.track_stock', true)
            ->where(fn ($query) => $query->whereRaw($confirmed.' <> COALESCE(warehouse.units, 0)')
                ->orWhereRaw($confirmed.' <> COALESCE(billed.units, 0)'));
        if ($open->exists()) {
            throw new DomainException('Reconcile outstanding pre-cutover purchase receipts to warehouse quantities and posted bills first.');
        }
    }

    private function journalLines(int $companyId, int $accountId)
    {
        return DB::table('journal_lines as lines')->join('journal_entries as journal', 'journal.id', '=', 'lines.journal_entry_id')
            ->where('journal.company_id', $companyId)->where('journal.status', 'posted')->where('lines.account_id', $accountId);
    }
}

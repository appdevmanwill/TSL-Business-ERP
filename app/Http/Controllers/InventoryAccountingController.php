<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Services\CompanyContext;
use App\Services\FinanceReviewSettings;
use App\Services\InventoryAccounting;
use App\Services\InventoryAccountingSetup;
use App\Services\InventoryCostLedger;
use App\Services\InventoryStockService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class InventoryAccountingController extends Controller
{
    public function show(Request $request, CompanyContext $context, InventoryAccountingSetup $setup, InventoryCostLedger $costs)
    {
        $company = $context->current($request);
        $today = $company->localNow()->toDateString();
        $asOf = $request->validate(['as_of' => 'nullable|date_format:Y-m-d|before_or_equal:'.$today])['as_of'] ?? $today;

        return DB::transaction(function () use ($request, $company, $today, $asOf, $setup, $costs) {
            $policy = InventoryAccountingPolicy::forCompany($company->id);
            $accounts = [];
            $opening = [];
            $reconciliation = [];
            $valuation = [];
            $canConfigure = app(FinanceReviewSettings::class)->canManage($company, $request->user())
                && $request->user()->hasPermission($company->id, 'journals.post');
            $canActivate = ! $policy && $canConfigure;
            if ($canActivate) {
                $accounts = Account::where('company_id', $company->id)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'type', 'subtype']);
                $quantities = $setup->quantities($company->id);
                $serials = DB::table('inventory_serials')->where('company_id', $company->id)->whereIn('product_id', array_keys($quantities))
                    ->whereNotNull('warehouse_id')->orderBy('serial_number')->get(['product_id', 'serial_number'])->groupBy('product_id');
                $opening = Product::where('company_id', $company->id)->whereKey(array_keys($quantities))->orderBy('sku')
                    ->get(['id', 'sku', 'name', 'track_serials'])->map(fn (Product $product) => $product->toArray() + [
                        'quantity_units' => $quantities[$product->id], 'serials' => $serials->get($product->id, collect())->pluck('serial_number'),
                    ]);
            }
            if ($policy) {
                if ($asOf < $policy->effective_on) {
                    throw new DomainException('Choose a date on or after the inventory accounting cutover.');
                }
                $events = $costs->entries($company->id)->where('entry_date', '<=', $asOf);
                $valuation = (clone $events)->join('products', 'products.id', '=', 'inventory_valuations.product_id')
                    ->where('products.company_id', $company->id)
                    ->selectRaw('products.id, products.sku, products.name, products.specific_costing, SUM(quantity_units) AS quantity_units, SUM(value_minor) AS gross_minor,
                        SUM(allowance_minor) AS allowance_minor, SUM(value_minor - allowance_minor) AS value_minor')
                    ->groupBy('products.id', 'products.sku', 'products.name', 'products.specific_costing')->havingRaw('SUM(quantity_units) <> 0 OR SUM(value_minor) <> 0')
                    ->orderBy('products.sku')->paginate(24)->withQueryString()
                    ->through(fn ($row) => ['id' => (int) $row->id, 'sku' => $row->sku, 'name' => $row->name, 'specific_costing' => (bool) $row->specific_costing,
                        'quantity_units' => SupportedMinor::amount($row->quantity_units), 'gross_minor' => SupportedMinor::amount($row->gross_minor),
                        'allowance_minor' => SupportedMinor::amount($row->allowance_minor), 'value_minor' => SupportedMinor::amount($row->value_minor)]);
                $stock = SupportedMinor::amount((clone $events)->selectRaw('COALESCE(SUM(value_minor - allowance_minor), 0) AS amount')->value('amount'));
                $accrued = (clone $events)->where('kind', 'receipt')->selectRaw('COALESCE(SUM(value_minor), 0) AS amount')->value('amount');
                $returned = (clone $events)->where('kind', 'supplier_return')->selectRaw('COALESCE(SUM(receipt_relief_minor), 0) AS amount')->value('amount');
                $cleared = DB::table('inventory_bill_allocations as settlement')->join('business_documents as bill', 'bill.id', '=', 'settlement.business_document_id')
                    ->where('bill.company_id', $company->id)->whereIn('bill.status', ['posted', 'paid'])->where('bill.issue_date', '<=', $asOf)
                    ->selectRaw('COALESCE(SUM(settlement.cleared_minor), 0) AS amount')->value('amount');
                $dispatched = (clone $events)->where('offset_account_id', $policy->dispatched_account_id)
                    ->selectRaw('COALESCE(-SUM(value_minor - allowance_minor), 0) AS amount')->value('amount');
                $recognized = DB::table('inventory_dispatch_releases')->where('company_id', $company->id)->where('entry_date', '<=', $asOf)
                    ->selectRaw('COALESCE(SUM(cost_minor), 0) AS amount')->value('amount');
                foreach ([
                    'Stock on hand' => [$policy->inventory_account_id, $stock, 1],
                    'Goods received and not invoiced' => [$policy->receipts_account_id, SupportedMinor::sum([$accrued, -$cleared, -$returned]), -1],
                    'Goods awaiting sale' => [$policy->dispatched_account_id, SupportedMinor::difference($dispatched, $recognized), 1],
                ] as $label => [$account, $expected, $direction]) {
                    $actual = $direction * $setup->balance($company->id, $account, $asOf);
                    $reconciliation[] = ['label' => $label, 'account_id' => $account, 'expected_minor' => $expected,
                        'ledger_minor' => $actual, 'difference_minor' => SupportedMinor::difference($actual, $expected)];
                }
            }

            return Inertia::render('Inventory/Accounting', ['policy' => $policy, 'canActivate' => $canActivate, 'canIdentify' => $policy && $canConfigure,
                'methods' => InventoryAccountingSetup::METHODS,
                'accounts' => $accounts, 'opening' => $opening, 'today' => $today, 'asOf' => $asOf, 'valuation' => $valuation, 'reconciliation' => $reconciliation]);
        });
    }

    public function activate(Request $request, CompanyContext $context, InventoryAccountingSetup $setup)
    {
        $company = $context->current($request);
        $data = $request->validate(array_fill_keys(InventoryAccountingPolicy::ACCOUNTS, 'required|integer|min:1') + [
            'method' => ['required', Rule::in(array_keys(InventoryAccountingSetup::METHODS))], 'reference' => 'required|string|min:8|max:240',
            'identified_products' => 'array|max:1500', 'identified_products.*' => 'required|integer|min:1|distinct',
            'opening_lines' => 'array|max:1500', 'opening_lines.*' => 'array:product_id,quantity,amount,received_on,serial_number',
            'opening_lines.*.product_id' => 'required|integer|min:1',
            'opening_lines.*.quantity' => ['required', 'regex:'.InventoryStockService::QUANTITY_PATTERN],
            'opening_lines.*.amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'opening_lines.*.received_on' => 'required|date_format:Y-m-d',
            'opening_lines.*.serial_number' => 'nullable|string|max:120',
            'confirmed' => 'accepted',
        ]);
        $setup->activate($company, $request->user(), $data);

        return back()->with('success', 'Inventory accounting activated against the reconciled opening stock.');
    }

    public function identify(Request $request, CompanyContext $context, InventoryAccountingSetup $setup)
    {
        $company = $context->current($request);
        $data = $request->validate(['sku' => 'required|string|max:80', 'reference' => 'required|string|min:8|max:240', 'confirmed' => 'accepted']);
        $setup->identifyProduct($company, $request->user(), strtoupper($data['sku']), $data['reference']);

        return back()->with('success', 'Individual costing is enabled for the selected SKU.');
    }

    public function recognize(Request $request, CompanyContext $context, InventoryAccounting $accounting, InventoryOperation $operation)
    {
        $company = $context->current($request);
        abort_unless($operation->company_id === $company->id, 404);
        $data = $request->validate(['invoice_number' => 'required|string|max:50', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $invoice = BusinessDocument::where('company_id', $company->id)->where('number', $data['invoice_number'])->where('type', 'invoice')
            ->whereIn('status', ['posted', 'paid'])->value('id');
        if (! $invoice) {
            throw new DomainException('Choose a posted sales invoice from this company.');
        }
        $accounting->releaseDispatch($company, $request->user(), $operation, (int) $invoice);

        return back()->with('success', 'Dispatch cost recognized.');
    }
}

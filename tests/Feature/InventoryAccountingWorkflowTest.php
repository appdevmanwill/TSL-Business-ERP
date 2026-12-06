<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\FinancialBudgetVersion;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryDispatch;
use App\Models\InventoryNrvReview;
use App\Models\InventoryOperation;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Project;
use App\Models\SupplierRecovery;
use App\Models\SupplierRecoverySettlement;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AnnualFinancialBudget;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentService;
use App\Services\FinancialDimensions;
use App\Services\InventoryAccountingSetup;
use App\Services\InventoryCostLedger;
use App\Services\InventoryNrvReviews;
use App\Services\InventoryStockService;
use App\Services\JournalService;
use App\Services\Money;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\FinancialHistoryValidator;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProcurementBillMatcher;
use App\Services\ProcurementService;
use App\Services\ProjectProfitability;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;
use ZipArchive;

final class InventoryAccountingWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_individual_costs_follow_the_serial_through_repair_write_down_sale_and_return(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts] = $this->fixture();
        $product->update(['track_serials' => true]);
        $day = $company->localNow()->toDateString();
        $serials = [['serial_number' => 'A-ORIGINAL'], ['serial_number' => 'B-NEWER']];
        $opening = $this->prepare($company, $owner, $product, $warehouse, 'opening', '2', ['serial_entries' => $serials]);
        $this->approve($company, $reviewer, $opening);
        $other = Product::create(['company_id' => $company->id, 'sku' => 'POOL-TEST', 'name' => 'Synthetic pooled stock',
            'type' => 'product', 'track_stock' => true, 'active' => true]);
        $this->approve($company, $reviewer, $this->prepare($company, $owner, $other, $warehouse, 'opening', '1'));
        $openingJournal = app(JournalService::class)->post($company->id, $day, 'Verified synthetic opening balance', [
            ['account_id' => $accounts['inventory_account_id'], 'debit_minor' => 34000],
            ['account_id' => $this->account($company, '3000'), 'credit_minor' => 34000],
        ], 'opening', userId: $owner->id);
        $activation = $this->activation($company, $product, $accounts, 'weighted_average');
        $activation['identified_products'] = [$product->id];
        $activation['opening_lines'] = [
            ['product_id' => $product->id, 'quantity' => '1', 'amount' => '100.00', 'received_on' => $company->localNow()->subDays(2)->toDateString(), 'serial_number' => 'A-ORIGINAL'],
            ['product_id' => $product->id, 'quantity' => '1', 'amount' => '180.00', 'received_on' => $day, 'serial_number' => 'B-NEWER'],
            ['product_id' => $other->id, 'quantity' => '1', 'amount' => '60.00', 'received_on' => $day],
        ];
        $this->useActor($company, $owner);
        $invalid = $activation;
        $invalid['opening_lines'][1]['serial_number'] = 'a-original';
        $this->postJson('/inventory/accounting', $invalid)->assertUnprocessable();
        $this->assertDatabaseCount('inventory_accounting_policies', 0);
        $this->post('/inventory/accounting', $activation)->assertRedirect()->assertSessionHasNoErrors();
        $policy = InventoryAccountingPolicy::forCompany($company->id);
        $this->assertSame(InventoryAccountingPolicy::SPECIFIC, $policy->methodFor($product->id));
        $this->assertSame('weighted_average', $policy->methodFor($other->id));
        $this->postJson('/inventory/accounting/identified-products', ['sku' => $other->sku, 'reference' => 'Finance classification',
            'confirmed' => true])->assertUnprocessable();

        $depot = Warehouse::create(['company_id' => $company->id, 'name' => 'Synthetic OEM repairs', 'active' => true, 'repair_only' => true]);
        $serial = ['serial_entries' => [$serials[1]]];
        $sent = $this->prepare($company, $owner, $product, $warehouse, 'repair_send', '1', $serial + ['destination_warehouse_id' => $depot->id]);
        $this->approve($company, $reviewer, $sent);
        $returned = $this->prepare($company, $owner, $product, $depot, 'repair_return', '1',
            $serial + ['original_repair_id' => $sent->id, 'destination_warehouse_id' => $warehouse->id]);
        $this->approve($company, $reviewer, $returned);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('inventory_identified_amounts', 2);

        $assess = '/inventory/accounting/nrv';
        $input = ['sku' => $product->sku, 'assessed_on' => $day, 'selling_price' => '150.00', 'completion_cost' => '0.00',
            'selling_cost' => '0.00', 'reference' => 'Synthetic individual sale estimate', 'confirmed' => true];
        $decision = ['decision' => 'approve', 'review_reference' => 'Synthetic reviewed serial evidence', 'confirmed' => true];
        $this->useActor($company, $owner);
        $this->postJson($assess, $input + ['idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->post($assess, $input + ['serial_number' => 'b-newer', 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $writeDown = InventoryNrvReview::sole();
        $this->assertSame('B-NEWER', $writeDown->serial_number);
        $this->assertSame(18000, $writeDown->gross_minor);
        $this->assertSame(3000, $writeDown->write_down_minor);
        $this->useActor($company, $reviewer);
        $this->post($assess.'/'.$writeDown->id.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_identified_units', ['serial_number' => 'A-ORIGINAL', 'remaining_allowance_minor' => 0]);

        $docs = app(DocumentService::class);
        $invoice = $docs->create($company->id, ['type' => 'invoice', 'issue_date' => $day, 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic individual stock customer'], 'lines' => [
                ['product_id' => $product->id, 'description' => $product->name, 'quantity' => '1', 'unit_price_minor' => 24000],
            ]], $owner->id);
        $docs->post($invoice, $owner->id);
        $issue = $this->prepare($company, $owner, $product, $warehouse, 'issue', '1',
            $serial + ['business_document_id' => $invoice->id, 'destination' => 'Synthetic Uyo site']);
        $this->approve($company, $reviewer, $issue);
        $this->assertEntry($issue, [$accounts['inventory_account_id'] => -15000, $accounts['dispatched_account_id'] => 15000]);
        $this->assertDatabaseHas('inventory_dispatch_releases', ['business_document_id' => $invoice->id, 'cost_minor' => 15000]);
        $this->assertDatabaseHas('inventory_identified_units', ['serial_number' => 'A-ORIGINAL', 'remaining_minor' => 10000, 'remaining_units' => 10000]);
        $returned = $this->prepare($company, $owner, $product, $warehouse, 'return', '1', $serial + ['original_issue_id' => $issue->id]);
        $this->approve($company, $reviewer, $returned);
        $this->assertEntry($returned, [$accounts['inventory_account_id'] => 15000, $accounts['cost_of_sales_account_id'] => -15000]);
        $this->assertDatabaseHas('inventory_identified_units', ['serial_number' => 'B-NEWER', 'remaining_minor' => 18000, 'remaining_allowance_minor' => 3000]);
        $this->useActor($company, $owner);
        $this->post($assess, ['selling_price' => '160.00'] + $input
            + ['serial_number' => 'B-NEWER', 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $recovery = InventoryNrvReview::latest('id')->firstOrFail();
        $this->assertSame(1000, $recovery->reversal_minor);
        $this->useActor($company, $reviewer);
        $this->post($assess.'/'.$recovery->id.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();

        $both = $this->prepare($company, $owner, $product, $warehouse, 'issue', '2', ['serial_entries' => $serials, 'destination' => 'Synthetic replacement site']);
        $this->approve($company, $reviewer, $both);
        $partial = $this->prepare($company, $owner, $product, $warehouse, 'return', '1', $serial + ['original_issue_id' => $both->id]);
        $this->approve($company, $reviewer, $partial);
        $this->assertEntry($partial, [$accounts['inventory_account_id'] => 16000, $accounts['dispatched_account_id'] => -16000]);
        $this->assertSame(22000, app(InventoryAccountingSetup::class)->balance($company->id, $accounts['inventory_account_id']));
        $this->assertSame(34000, (int) $openingJournal->lines()->where('account_id', $accounts['inventory_account_id'])->sole()->debit_minor);

        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($path)['manifest'];
        $this->assertSame(2, $manifest['counts']['inventory_identified_units']);
        $rows = collect(iterator_to_array($inspector->rows($path, $manifest)));
        $unit = $rows->where('entity', 'inventory_identified_units')->firstWhere('record.serial_number', 'B-NEWER')['record'];
        $this->assertSame(18000, $unit['remaining_minor']);
        $this->assertSame(2000, $unit['remaining_allowance_minor']);
        app(FinancialHistoryValidator::class)->check($path, $manifest);
    }

    public function test_individual_receipt_rounding_and_reviewed_supplier_credits_keep_the_original_unit_amounts(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role] = $this->fixture(creditReviewer: true);
        $product->update(['track_serials' => true]);
        $day = $company->localNow()->toDateString();
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', array_replace($this->activation($company, $product, $accounts, 'fifo'), ['opening_lines' => []]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $decision = ['sku' => $product->sku, 'reference' => 'Finance classification for a new serial-tracked SKU', 'confirmed' => true];
        $this->useActor($company, $reviewer);
        $this->postJson('/inventory/accounting/identified-products', $decision)->assertForbidden();
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting/identified-products', $decision)->assertRedirect()->assertSessionHasNoErrors();
        [$order, $receipt] = $this->purchase($company, $owner, $reviewer, $role, $product);
        $serials = [['serial_number' => 'PO-Z'], ['serial_number' => 'PO-MIDDLE'], ['serial_number' => 'PO-A']];
        $source = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '3', [
            'purchase_receipt_line_id' => $receipt->id, 'receipt_exchange_rate' => '0.01017', 'serial_entries' => $serials,
        ]);
        $this->approve($company, $reviewer, $source);
        $this->assertSame(['PO-Z' => 10, 'PO-MIDDLE' => 11, 'PO-A' => 10], DB::table('inventory_identified_units')->orderBy('id')->pluck('remaining_minor', 'serial_number')->all());
        $unbilled = $this->prepare($company, $owner, $product, $warehouse, 'supplier_return', '1', [
            'source_receipt_operation_id' => $source->id, 'serial_entries' => [$serials[2]],
        ]);
        $this->approve($company, $reviewer, $unbilled);
        $this->assertEntry($unbilled, [$accounts['receipts_account_id'] => 10, $accounts['inventory_account_id'] => -10]);

        $bill = app(ProcurementBillMatcher::class)->createBill($company, $owner, $order, [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'exchange_rate' => '0.01017', 'invoice_reference' => 'IDENTIFIED-BILL-200',
            'invoice_total' => '21.50', 'invoice_tax' => '1.50', 'lines' => [['receipt_line_id' => $receipt->id, 'quantity' => '2', 'unit_price' => '10.00']],
        ]);
        $this->useActor($company, $owner);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_bill_allocations', ['business_document_id' => $bill->id, 'cleared_minor' => 21]);
        $billed = $this->prepare($company, $owner, $product, $warehouse, 'billed_supplier_return', '1', [
            'source_receipt_operation_id' => $source->id, 'supplier_bill_number' => $bill->number, 'serial_entries' => [$serials[1]],
        ]);
        $this->useActor($company, $reviewer);
        $url = '/inventory/movements/'.$billed->id;
        $this->post($url.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_credit', $billed->fresh()->status);
        $this->useActor($company, $owner);
        $this->postJson('/inventory/products/'.$product->id.'/movements', [
            'kind' => 'issue', 'warehouse_id' => $warehouse->id, 'quantity' => '1', 'movement_date' => $day, 'destination' => 'Synthetic site',
            'serial_entries' => [$serials[1]], 'reference' => 'Competing movement', 'reason' => 'Check reviewed supplier credit reservation',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonPath('message', 'A selected serial is reserved for a reviewed supplier credit.');
        $this->post($url.'/supplier-credit', ['issue_date' => $day, 'reference' => 'IDENTIFIED-CREDIT-100', 'confirmed' => true,
            'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $credit = BusinessDocument::where('type', 'purchase_credit')->sole();
        $this->useActor($company, $reviewer);
        $this->post('/documents/view/'.$credit->id.'/approve', ['expected_revision' => $credit->draftRevision(), 'confirmed' => true,
            'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/documents/view/'.$credit->id.'/post', ['expected_revision' => $credit->fresh()->draftRevision()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $billed->fresh()->status);
        $this->assertDatabaseHas('inventory_valuations', ['inventory_operation_id' => $billed->id, 'value_minor' => -11]);
        $this->assertSame(['units' => 10000, 'value' => 10], app(InventoryCostLedger::class)->totals($company->id, $product->id));

        Storage::fake('local');
        $archive = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($archive);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        $this->assertSame(5, $manifest['counts']['inventory_identified_amounts']);
        app(FinancialHistoryValidator::class)->check($path, $manifest);
    }

    public function test_consolidated_stock_credits_use_original_line_vat_after_service_credit_on_the_same_order(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role] = $this->fixture(creditReviewer: true);
        $day = $company->localNow()->toDateString();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'fifo'))->assertRedirect()->assertSessionHasNoErrors();
        $supplier = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic foreign consolidated supplier', 'type' => 'supplier']);
        $procurement = app(ProcurementService::class);
        $procurement->setLimit($company, $owner, $role, 10000);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $defaultLine = ['tax_code_id' => $tax->id, 'account_id' => $this->account($company, '6000'), 'unit_price' => '1.00'];
        $orders = $receipts = [];
        foreach ([1, 2] as $index) {
            $items = [['description' => 'Synthetic foreign service '.$index, 'quantity' => '1'] + $defaultLine];
            if ($index === 2) {
                $items[] = ['description' => 'Synthetic foreign stock', 'quantity' => '2', 'product_id' => $product->id] + $defaultLine;
            }
            $request = $procurement->submit($company, $owner, ['supplier_id' => $supplier->id, 'purpose' => 'Synthetic split foreign VAT',
                'currency' => 'USD', 'exchange_rate' => '1.09', 'lines' => $items]);
            $procurement->review($company, $reviewer, $request, true, null);
            $order = $procurement->issue($company, $owner, $request);
            $orders[] = $order->id;
            $received = $procurement->receive($company, $reviewer, $order, [
                'received_on' => $day, 'reference' => 'Synthetic confirmed delivery '.$index,
                'lines' => $request->lines()->get()->map(fn ($line) => ['line_id' => $line->id, 'quantity' => Money::toDecimal($line->quantity_units, 4)])->all(),
            ]);
            $receipts = array_merge($receipts, $received->lines()->orderBy('id')->get()->all());
        }
        $source = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '2',
            ['purchase_receipt_line_id' => $receipts[2]->id, 'receipt_exchange_rate' => '1.09']);
        $this->approve($company, $reviewer, $source);
        $bill = app(ProcurementBillMatcher::class)->createForOrders($company, $owner, $orders, [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'exchange_rate' => '1.09',
            'invoice_reference' => 'Synthetic mixed foreign tax bill', 'invoice_total' => '4.31', 'invoice_tax' => '0.31',
            'lines' => array_map(fn ($receipt) => ['receipt_line_id' => $receipt->id,
                'quantity' => Money::toDecimal($receipt->quantity_units, 4), 'unit_price' => '1.00'], $receipts),
        ]);
        $this->useActor($company, $owner);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(34, $bill->fresh()->metadata['base_tax_minor']);
        $service = app(DocumentService::class)->create($company->id, [
            'type' => 'purchase_credit', 'source_document_id' => $bill->id, 'issue_date' => $day,
            'lines' => [['source_line_id' => $bill->lines()->get()[1]->id, 'unit_price_minor' => 100]],
        ], $owner->id);
        $this->post('/documents/view/'.$service->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(9, $service->fresh()->metadata['base_tax_minor']);
        foreach ([1, 2] as $sequence) {
            $movement = $this->prepare($company, $owner, $product, $warehouse, 'billed_supplier_return', '1',
                ['source_receipt_operation_id' => $source->id, 'supplier_bill_number' => $bill->number]);
            $this->useActor($company, $reviewer);
            $this->post('/inventory/movements/'.$movement->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
            $this->useActor($company, $owner);
            $this->post('/inventory/movements/'.$movement->id.'/supplier-credit', ['issue_date' => $day,
                'reference' => 'Synthetic fractional VAT credit '.$sequence, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
                ->assertRedirect()->assertSessionHasNoErrors();
            $credit = BusinessDocument::where('inventory_supplier_return_id', $movement->id)->sole();
            $url = '/documents/view/'.$credit->id;
            $this->useActor($company, $reviewer);
            $this->post($url.'/approve', ['expected_revision' => $credit->draftRevision(), 'confirmed' => true,
                'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
            $this->post($url.'/post', ['expected_revision' => $credit->fresh()->draftRevision()])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(8, $credit->fresh()->metadata['base_tax_minor']);
        }
        $this->assertSame(108, $bill->fresh()->balance_minor);
    }

    public function test_mixed_order_bill_and_linked_stock_credit_use_the_original_project_and_cost_code(): void
    {
        Storage::fake('local');
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role] = $this->fixture(creditReviewer: true);
        $day = $company->localNow()->toDateString();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'fifo'))->assertRedirect()->assertSessionHasNoErrors();
        $supplier = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic consolidated supplier', 'type' => 'supplier']);
        $procurement = app(ProcurementService::class);
        $procurement->setLimit($company, $owner, $role, 500000);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $dimensions = app(FinancialDimensions::class);
        $dimensions->requireCodes($company, $owner, true);
        $orders = $projects = $codes = $receipts = [];
        foreach ([1, 2] as $index) {
            $customer = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic client '.$index]);
            $project = app(ProjectService::class)->save($company, $owner, ['code' => 'PO-SPLIT-'.$index, 'name' => 'Synthetic project '.$index,
                'status' => 'active', 'currency' => 'NGN', 'budget' => '2000', 'contact_id' => $customer->id, 'manager_id' => $owner->id]);
            $code = $dimensions->saveCatalog($company, $owner, 'cost_code', null, ['code' => 'SPLIT-'.$index, 'name' => 'Order code '.$index, 'active' => true]);
            $defaultLine = ['tax_code_id' => $tax->id, 'account_id' => $this->account($company, '6000')];
            $lines = [['description' => 'Synthetic services '.$index, 'quantity' => '1', 'unit_price' => (string) ($index * 100)] + $defaultLine];
            if ($index === 2) {
                $lines[] = ['description' => 'Synthetic warehouse stock', 'quantity' => '2', 'unit_price' => '300', 'product_id' => $product->id] + $defaultLine;
            }
            $request = $procurement->submit($company, $owner, ['supplier_id' => $supplier->id, 'project_id' => $project->id,
                'cost_code_id' => $code->id, 'purpose' => 'Synthetic project purchase', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => $lines]);
            $procurement->review($company, $reviewer, $request, true, null);
            $order = $procurement->issue($company, $owner, $request);
            $delivery = $procurement->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Confirmed delivery '.$index,
                'lines' => $request->lines()->get()->map(fn ($ordered) => ['line_id' => $ordered->id, 'quantity' => Money::toDecimal($ordered->quantity_units, 4)])->all()]);
            $orders[] = $order;
            $projects[] = $project;
            $codes[] = $code;
            $receipts = array_merge($receipts, $delivery->lines()->orderBy('id')->get()->all());
        }
        $source = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '2', ['purchase_receipt_line_id' => $receipts[2]->id]);
        $this->approve($company, $reviewer, $source);
        $bill = app(ProcurementBillMatcher::class)->createForOrders($company, $owner, array_column($orders, 'id'), [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'exchange_rate' => '1', 'invoice_reference' => 'Synthetic mixed purchase',
            'invoice_total' => '967.50', 'invoice_tax' => '67.50', 'lines' => [
                ['receipt_line_id' => $receipts[0]->id, 'quantity' => '1', 'unit_price' => '100'],
                ['receipt_line_id' => $receipts[1]->id, 'quantity' => '1', 'unit_price' => '200'],
                ['receipt_line_id' => $receipts[2]->id, 'quantity' => '2', 'unit_price' => '300'],
            ],
        ]);
        $this->assertNull($bill->project_id);
        $this->useActor($company, $owner);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $journal = JournalEntry::where('source_type', 'business_document')->where('source_id', $bill->id)->sole();
        $ap = $journal->lines()->where('account_id', $this->account($company, '2000'))->sole();
        $this->assertSame(96750, $ap->credit_minor);
        $this->assertNull($ap->purchase_bill_match_order_id);
        $reporting = app(ProjectService::class);
        foreach ([0 => [10000, 10000, 750], 1 => [20000, 80000, 6000]] as $index => [$expense, $spend, $vat]) {
            $actual = $reporting->actuals($projects[$index], $day);
            $this->assertSame($expense, $actual['cost_minor']);
            $this->assertSame($spend, $actual['purchasing_budget']['posted_spend_minor']);
            $budget = new FinancialBudgetVersion(['project_id' => $projects[$index]->id, 'cost_code_id' => $codes[$index]->id, 'amount_minor' => 100000]);
            $this->assertSame($expense, app(AnnualFinancialBudget::class)->usage($company, $budget, $day, $day, $day)['actual_minor']);
            $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $this->account($company, '1150'),
                'cost_code_id' => $codes[$index]->id, 'debit_minor' => $vat]);
        }
        $margins = collect(app(ProjectProfitability::class)->report($company->id, $day, $day)['projects'])->keyBy('id');
        $this->assertSame(10000, $margins[$projects[0]->id]['cost_minor']);
        $this->assertSame(20000, $margins[$projects[1]->id]['cost_minor']);
        $return = $this->prepare($company, $owner, $product, $warehouse, 'billed_supplier_return', '1',
            ['source_receipt_operation_id' => $source->id, 'supplier_bill_number' => $bill->number]);
        $this->useActor($company, $reviewer);
        $this->post('/inventory/movements/'.$return->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->useActor($company, $owner);
        $this->post('/inventory/movements/'.$return->id.'/supplier-credit', ['issue_date' => $day, 'reference' => 'Scoped supplier credit',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $credit = BusinessDocument::where('type', 'purchase_credit')->sole();
        $this->assertSame($projects[1]->id, $credit->project_id);
        $this->useActor($company, $reviewer);
        $creditUrl = '/documents/view/'.$credit->id;
        $this->post($creditUrl.'/approve', ['expected_revision' => $credit->draftRevision(), 'confirmed' => true,
            'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($creditUrl.'/post', ['expected_revision' => $credit->fresh()->draftRevision()])->assertRedirect()->assertSessionHasNoErrors();
        $creditJournal = JournalEntry::where('source_type', 'business_document')->where('source_id', $credit->id)->sole();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $creditJournal->id, 'account_id' => $accounts['inventory_account_id'],
            'cost_code_id' => $codes[1]->id, 'credit_minor' => 30000]);
        $this->assertSame(64500, $bill->fresh()->balance_minor);
        $this->assertSame(10000, $reporting->actuals($projects[0], $day)['purchasing_budget']['posted_spend_minor']);
        $this->assertSame(50000, $reporting->actuals($projects[1], $day)['purchasing_budget']['posted_spend_minor']);

        $this->useActor($company, $owner);
        $original = $bill->lines()->get();
        $this->get('/documents/view/'.$bill->id)->assertInertia(fn ($page) => $page->where('canCreditOtherLines', true)
            ->where('requiresStockReturnForCredit', true));
        $this->get('/documents/purchase_credit/create?source_document_id='.$bill->id)->assertInertia(fn ($page) => $page
            ->where('sourceDocuments.0.credit_context.requires_source_lines', true)
            ->where('sourceDocuments.0.lines.0.purchase_order_number', $orders[0]->number)
            ->where('sourceDocuments.0.lines.2.requires_stock_return', true));
        $ordinary = ['type' => 'purchase_credit', 'source_document_id' => $bill->id, 'issue_date' => $day,
            'reference' => 'Synthetic services allowance', 'lines' => [
                ['source_line_id' => $original[0]->id, 'unit_price_minor' => 4000],
                ['source_line_id' => $original[1]->id, 'unit_price_minor' => 7000],
            ]];
        $service = app(DocumentService::class);
        try {
            $service->create($company->id, array_replace($ordinary, [
                'lines' => [['source_line_id' => $original[2]->id, 'unit_price_minor' => 10000]],
            ]), $owner->id);
            $this->fail('A stock-backed line entered the ordinary credit workflow.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('reviewed supplier stock return', $error->getMessage());
        }
        $allowance = $service->create($company->id, $ordinary, $owner->id);
        $stale = $service->create($company->id, array_replace($ordinary, ['reference' => 'Synthetic competing allowance']), $owner->id);
        $this->assertSame(11825, $allowance->total_minor);
        $this->post('/documents/view/'.$allowance->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/documents/view/'.$stale->id.'/post')->assertUnprocessable()
            ->assertJsonPath('message', 'Creditable amounts changed since this draft was saved. Cancel and prepare the credit again.');
        $this->assertSame('draft', $stale->fresh()->status);
        $this->assertSame(52675, $bill->fresh()->balance_minor);
        $this->assertSame(6000, $reporting->actuals($projects[0], $day)['purchasing_budget']['posted_spend_minor']);
        $this->assertSame(43000, $reporting->actuals($projects[1], $day)['purchasing_budget']['posted_spend_minor']);
        $margins = collect(app(ProjectProfitability::class)->report($company->id, $day, $day)['projects'])->keyBy('id');
        $this->assertSame(6000, $margins[$projects[0]->id]['cost_minor']);
        $this->assertSame(13000, $margins[$projects[1]->id]['cost_minor']);
        $ordinaryJournal = JournalEntry::where('source_type', 'business_document')->where('source_id', $allowance->id)->sole();
        $this->assertSame(11825, $ordinaryJournal->lines()->where('account_id', $this->account($company, '2000'))->sole()->debit_minor);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $ordinaryJournal->id, 'account_id' => $this->account($company, '1150'),
            'cost_code_id' => $codes[1]->id, 'credit_minor' => 525]);
        $this->assertSame(10000, app(ProcurementBillMatcher::class)->matchedQuantities($orders[0])[$receipts[0]->id]);
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        app(FinancialHistoryValidator::class)->check($path, $manifest);
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)));
        $this->assertSame(11, $rows->where('entity', 'journal_lines')->pluck('record')
            ->filter(fn ($line) => isset($line['purchase_bill_match_order_id']))->count());
        $own = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'own'));
        $ownManifest = app(PackageInspector::class)->inspect($own)['manifest'];
        $this->assertSame(2, $ownManifest['counts']['purchase_bill_match_orders']);
        app(FinancialHistoryValidator::class)->check($own, $ownManifest);
    }

    #[DataProvider('inventoryNrvMethods')]
    public function test_reviewed_inventory_nrv_follows_stock_at_carrying_value_and_reverses_only_remaining_loss(string $method, int $allowance): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts] = $this->fixture();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, $method))->assertRedirect()->assertSessionHasNoErrors();

        $url = '/inventory/accounting/nrv';
        $day = $company->localNow()->toDateString();
        $estimate = ['sku' => $product->sku, 'assessed_on' => $day, 'selling_price' => '140.00', 'completion_cost' => '10.00',
            'selling_cost' => '10.00', 'reference' => 'Verified synthetic selling and completion estimates', 'confirmed' => true,
            'idempotency_key' => (string) Str::uuid()];
        $decision = ['confirmed' => true, 'decision' => 'approve', 'review_reference' => 'Independent price and costing review'];
        $this->post($url, $estimate)->assertRedirect()->assertSessionHasNoErrors();
        $review = InventoryNrvReview::sole();
        $this->assertSame($allowance, $review->write_down_minor);
        $this->assertSame(0, $review->reversal_minor);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->postJson($url, array_replace($estimate, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $this->postJson("$url/{$review->id}/review", $decision)->assertForbidden();
        $this->get("$url/{$review->id}")->assertInertia(fn ($page) => $page->where('selected.status', 'pending')->where('canReview', false));

        $this->useActor($company, $reviewer);
        $this->get("$url/{$review->id}")->assertInertia(fn ($page) => $page->where('canReview', true));
        $this->post("$url/{$review->id}/review", $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson("$url/{$review->id}/review", $decision)->assertUnprocessable();
        $this->assertSame('posted', $review->fresh()->status);
        $writeDown = JournalEntry::where('source_type', InventoryNrvReviews::SOURCE)->sole();
        $this->assertLines($writeDown, [$accounts['inventory_account_id'] => -$allowance, $accounts['variance_account_id'] => $allowance]);

        $carrying = 38000 - $allowance;
        $issue = $this->prepare($company, $owner, $product, $warehouse, 'issue', '3', ['destination' => 'Synthetic customer']);
        $this->approve($company, $reviewer, $issue);
        $this->assertEntry($issue, [$accounts['inventory_account_id'] => -$carrying, $accounts['dispatched_account_id'] => $carrying]);
        $this->assertSame(['units' => 0, 'value' => 0, 'allowance' => 0], app(InventoryCostLedger::class)->valuationTotals($company->id, $product->id));

        $sales = app(DocumentService::class);
        $invoice = $sales->create($company->id, ['type' => 'invoice', 'issue_date' => $day, 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'inline', 'contact_name' => 'Synthetic NRV buyer', 'lines' => [['description' => 'Synthetic stock', 'unit_price_minor' => 15000, 'quantity' => '3']]], $owner->id);
        $sales->post($invoice, $owner->id);
        $this->post('/inventory/movements/'.$issue->id.'/recognize-cost', ['invoice_number' => $invoice->number,
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $release = JournalEntry::where('source_type', 'inventory_dispatch_release')->sole();
        $this->assertLines($release, [$accounts['cost_of_sales_account_id'] => $carrying, $accounts['dispatched_account_id'] => -$carrying]);

        $returned = $this->prepare($company, $owner, $product, $warehouse, 'return', '3', ['original_issue_id' => $issue->id]);
        $this->approve($company, $reviewer, $returned);
        $this->assertEntry($returned, [$accounts['inventory_account_id'] => $carrying, $accounts['cost_of_sales_account_id'] => -$carrying]);
        $this->get('/inventory/accounting')->assertInertia(fn ($page) => $page->where('valuation.data.0.gross_minor', 38000)
            ->where('valuation.data.0.allowance_minor', $allowance)->where('valuation.data.0.value_minor', $carrying)
            ->where('reconciliation.0.difference_minor', 0)->where('reconciliation.1.difference_minor', 0)->where('reconciliation.2.difference_minor', 0));

        $this->useActor($company, $owner);
        $estimate['selling_price'] = '300.00';
        $estimate['idempotency_key'] = (string) Str::uuid();
        $this->post($url, $estimate)->assertRedirect()->assertSessionHasNoErrors();
        $reversal = InventoryNrvReview::latest('id')->firstOrFail();
        $this->assertSame(0, $reversal->allowance_minor);
        $this->assertSame($allowance, $reversal->reversal_minor);
        $this->useActor($company, $reviewer);
        $this->post("$url/{$reversal->id}/review", $decision)->assertRedirect()->assertSessionHasNoErrors();
        $journal = JournalEntry::where('source_type', InventoryNrvReviews::SOURCE)->where('source_id', $reversal->id)->sole();
        $this->assertLines($journal, [$accounts['inventory_account_id'] => $allowance, $accounts['variance_account_id'] => -$allowance]);
        $this->assertSame(['units' => 30000, 'value' => 38000, 'allowance' => 0], app(InventoryCostLedger::class)->valuationTotals($company->id, $product->id));
        $this->assertSame('posted', $writeDown->fresh()->status);

        $this->useActor($company, $owner);
        $estimate['idempotency_key'] = (string) Str::uuid();
        $this->post($url, $estimate)->assertRedirect()->assertSessionHasNoErrors();
        $unchanged = InventoryNrvReview::latest('id')->firstOrFail();
        $this->useActor($company, $reviewer);
        $this->post("$url/{$unchanged->id}/review", $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $unchanged->fresh()->status);
        $this->assertDatabaseMissing('journal_entries', ['source_type' => InventoryNrvReviews::SOURCE, 'source_id' => $unchanged->id]);

        Storage::fake('local');
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($export);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($path)['manifest'];
        $this->assertSame(3, $manifest['counts']['inventory_nrv_reviews']);
        app(FinancialHistoryValidator::class)->check($path, $manifest);
        $this->assertArchiveRejectsChangedNrv($path, $review->fresh()->inventory_valuation_id);
    }

    public static function inventoryNrvMethods(): array
    {
        return ['FIFO' => ['fifo', 6000], 'moving weighted average' => ['weighted_average', 2000]];
    }

    public function test_inventory_nrv_review_rechecks_stock_and_closed_periods_and_releases_declined_claims(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts] = $this->fixture();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'fifo'))->assertRedirect()->assertSessionHasNoErrors();
        $day = $company->localNow()->toDateString();
        $url = '/inventory/accounting/nrv';
        $estimate = ['sku' => $product->sku, 'assessed_on' => $day, 'selling_price' => '80', 'completion_cost' => '0', 'selling_cost' => '10',
            'reference' => 'Synthetic source reference', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $decision = ['confirmed' => true, 'decision' => 'approve', 'review_reference' => 'Independent price and costing review'];
        $this->post($url, $estimate)->assertRedirect()->assertSessionHasNoErrors();
        $review = InventoryNrvReview::sole();
        $decisionUrl = "$url/{$review->id}/review";

        [$other, $otherOwner] = $this->companyFixture();
        $this->useActor($other, $otherOwner);
        $this->get("$url/{$review->id}")->assertNotFound();
        $this->postJson($decisionUrl, $decision)->assertNotFound();

        $period = AccountingPeriod::where('company_id', $company->id)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->sole();
        $period->update(['status' => 'locked']);
        $this->useActor($company, $reviewer);
        $this->postJson($decisionUrl, $decision)->assertUnprocessable();
        $period->update(['status' => 'open']);
        $issue = $this->prepare($company, $owner, $product, $warehouse, 'adjust_out', '1');
        $this->approve($company, $reviewer, $issue);
        $this->postJson($decisionUrl, $decision)->assertUnprocessable()->assertJsonPath('message', 'The stock quantity or valuation changed. Decline this assessment and prepare it again.');
        $this->assertSame('pending', $review->fresh()->status);
        $this->assertDatabaseMissing('journal_entries', ['source_type' => InventoryNrvReviews::SOURCE]);
        $this->post($decisionUrl, array_replace($decision, ['decision' => 'decline']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('declined', $review->fresh()->status);
        $this->useActor($company, $owner);
        $this->post($url, array_replace($estimate, ['idempotency_key' => (string) Str::uuid()]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(20000, InventoryNrvReview::where('status', 'pending')->sole()->quantity_units);
    }

    public function test_fifo_receipt_accrual_partial_bill_clearance_invoice_release_and_returns_reconcile(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $reviewRole] = $this->fixture();
        $day = $company->localNow()->toDateString();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $activation = $this->activation($company, $product, $accounts, 'fifo');
        $wrongCutover = $activation;
        $wrongCutover['opening_lines'][0]['amount'] = '201.00';
        $this->postJson('/inventory/accounting', $wrongCutover)->assertUnprocessable()
            ->assertJsonPath('message', 'Opening stock value must equal the posted inventory control account balance.');
        $this->assertNull(InventoryAccountingPolicy::forCompany($company->id));
        $this->useActor($company, $reviewer);
        $this->postJson('/inventory/accounting', $activation)->assertForbidden();
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $activation)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/inventory/accounting', $activation)->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 1);

        $customer = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic Uyo customer']);
        $project = app(ProjectService::class)->save($company, $owner, ['code' => 'STOCK-PROJECT', 'name' => 'Synthetic stock project',
            'status' => 'active', 'currency' => 'NGN', 'budget' => '80000', 'contact_id' => $customer->id, 'manager_id' => $owner->id]);
        [$order, $receipt, $serviceReceipt] = $this->purchase($company, $owner, $reviewer, $reviewRole, $product, $project);
        $matcher = app(ProcurementBillMatcher::class);
        $bill = $matcher->createBill($company, $owner, $order, [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'invoice_reference' => 'Synthetic foreign invoice one',
            'exchange_rate' => '1100', 'invoice_total' => '15.75', 'invoice_tax' => '0.75', 'lines' => [
                ['receipt_line_id' => $receipt->id, 'quantity' => '1', 'unit_price' => '10.00'],
                ['receipt_line_id' => $serviceReceipt->id, 'quantity' => '1', 'unit_price' => '5.00'],
            ],
        ]);
        $this->postJson('/documents/view/'.$bill->id.'/post')->assertUnprocessable()
            ->assertJsonPath('message', 'Confirm and value all matched stock quantities in Inventory before posting this supplier bill.');
        $this->assertSame('draft', $bill->fresh()->status);
        $this->assertDatabaseCount('inventory_bill_allocations', 0);

        $receiptMovement = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '3', [
            'purchase_receipt_line_id' => $receipt->id, 'receipt_exchange_rate' => '1000',
        ]);
        $this->approve($company, $reviewer, $receiptMovement);
        $this->assertEntry($receiptMovement, [$accounts['inventory_account_id'] => 3000000, $accounts['receipts_account_id'] => -3000000]);
        $this->useActor($company, $owner);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDocumentEntry($bill, [$accounts['receipts_account_id'] => 1000000, $accounts['variance_account_id'] => 100000,
            $this->account($company, '6000') => 550000, $this->account($company, '1150') => 82500, $this->account($company, '2000') => -1732500]);
        $projectActuals = app(ProjectService::class)->actuals($project, $day);
        $this->assertSame(1650000, $projectActuals['purchasing_budget']['posted_spend_minor']);
        $this->assertSame(2000000, $projectActuals['purchasing_budget']['open_order_minor']);
        $second = $matcher->createBill($company, $owner, $order, [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'invoice_reference' => 'Synthetic foreign invoice two',
            'exchange_rate' => '950', 'invoice_total' => '21.50', 'invoice_tax' => '1.50',
            'lines' => [['receipt_line_id' => $receipt->id, 'quantity' => '2', 'unit_price' => '10.00']],
        ]);
        $this->post('/documents/view/'.$second->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDocumentEntry($second, [$accounts['receipts_account_id'] => 2000000, $accounts['variance_account_id'] => -100000,
            $this->account($company, '1150') => 142500, $this->account($company, '2000') => -2042500]);
        $this->assertDatabaseCount('inventory_bill_allocations', 2);

        $issue = $this->prepare($company, $owner, $product, $warehouse, 'issue', '2', ['destination' => 'Synthetic Uyo customer']);
        $this->approve($company, $reviewer, $issue);
        $this->assertEntry($issue, [$accounts['dispatched_account_id'] => 20000, $accounts['inventory_account_id'] => -20000]);
        $return = $this->prepare($company, $owner, $product, $warehouse, 'return', '1', ['original_issue_id' => $issue->id]);
        $this->approve($company, $reviewer, $return);
        $this->assertEntry($return, [$accounts['inventory_account_id'] => 10000, $accounts['dispatched_account_id'] => -10000]);
        $sales = app(DocumentService::class);
        $invoice = $sales->create($company->id, ['type' => 'invoice', 'issue_date' => $day, 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'existing', 'contact_id' => $customer->id, 'project_id' => $project->id,
            'lines' => [['description' => 'Delivered stock', 'unit_price_minor' => 20000, 'quantity' => '1']]], $owner->id);
        $recognition = ['invoice_number' => $invoice->number, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $route = '/inventory/movements/'.$issue->id.'/recognize-cost';
        $this->postJson($route, $recognition)->assertUnprocessable();
        $sales->post($invoice, $owner->id);
        $this->useActor($company, $owner);
        $this->postJson($route, $recognition)->assertForbidden();
        $this->useActor($company, $reviewer);
        $this->post($route, $recognition)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($route, $recognition)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $release = JournalEntry::where('company_id', $company->id)->where('source_type', 'inventory_dispatch_release')->sole();
        $this->assertLines($release, [$accounts['cost_of_sales_account_id'] => 10000, $accounts['dispatched_account_id'] => -10000]);
        $projectActuals = app(ProjectService::class)->actuals($project, $day);
        $this->assertSame(560000, $projectActuals['cost_minor']);
        $this->assertSame(20000, $projectActuals['revenue_minor']);
        $margin = app(ProjectProfitability::class)->report($company->id, $day, $day);
        $this->assertSame(560000, $margin['projects'][0]['cost_minor']);
        $this->assertSame(20000, $margin['clients'][0]['revenue_minor']);
        $this->assertSame(3550000, $projectActuals['purchasing_budget']['posted_spend_minor']);
        $this->assertSame(0, $projectActuals['purchasing_budget']['open_order_minor']);

        $secondReturn = $this->prepare($company, $owner, $product, $warehouse, 'return', '1', ['original_issue_id' => $issue->id]);
        $this->approve($company, $reviewer, $secondReturn);
        $this->assertEntry($secondReturn, [$accounts['cost_of_sales_account_id'] => -10000, $accounts['inventory_account_id'] => 10000]);
        $projectActuals = app(ProjectService::class)->actuals($project, $day);
        $this->assertSame(550000, $projectActuals['cost_minor']);
        $margin = app(ProjectProfitability::class)->report($company->id, $day, $day);
        $this->assertSame(550000, $margin['clients'][0]['cost_minor']);
        $this->assertSame(3550000, $projectActuals['purchasing_budget']['posted_spend_minor']);
        $this->assertSame(['units' => 60000, 'value' => 3038000], app(InventoryCostLedger::class)->totals($company->id, $product->id));
        $this->get('/inventory/accounting')->assertInertia(fn ($page) => $page->where('valuation.data.0.value_minor', 3038000)->where('valuation.data.0.quantity_units', 60000)
            ->where('reconciliation.0.difference_minor', 0)->where('reconciliation.1.difference_minor', 0)->where('reconciliation.2.difference_minor', 0));

        Storage::fake('local');
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $package = app(PrivateArtifacts::class)->absolute($export);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($package)['manifest'];
        $rows = collect(iterator_to_array($inspector->rows($package, $manifest)));
        $this->assertCount(6, $rows->where('entity', 'inventory_valuations'));
        $this->assertCount(2, $rows->where('entity', 'inventory_bill_allocations'));
        $this->assertCount(1, $rows->where('entity', 'inventory_dispatch_releases'));
    }

    public function test_catalog_invoice_quantity_controls_dispatch_cost_and_allows_a_reviewed_replacement(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts] = $this->fixture();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'fifo'))->assertRedirect()->assertSessionHasNoErrors();
        $other = Product::create(['company_id' => $company->id, 'sku' => 'SKU-WRONG', 'name' => 'Different service',
            'type' => 'service', 'active' => true]);
        $documents = app(DocumentService::class);
        $data = ['type' => 'invoice', 'issue_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic hardware buyer']];
        $wrong = $documents->create($company->id, $data + ['lines' => [
            ['product_id' => $other->id, 'description' => 'Different service', 'quantity' => '2', 'unit_price_minor' => 20000],
        ]], $owner->id);
        $documents->post($wrong, $owner->id);
        $invoice = $documents->create($company->id, $data + ['lines' => [
            ['product_id' => $product->id, 'description' => 'One billed router', 'quantity' => '1', 'unit_price_minor' => 20000],
        ]], $owner->id);
        $documents->post($invoice, $owner->id);
        $first = $this->prepare($company, $owner, $product, $warehouse, 'issue', '1', ['destination' => 'Synthetic buyer', 'business_document_id' => $invoice->id]);
        $competing = $this->prepare($company, $owner, $product, $warehouse, 'issue', '1', ['destination' => 'Synthetic buyer', 'business_document_id' => $invoice->id]);
        $this->approve($company, $reviewer, $first);
        $this->postJson('/inventory/movements/'.$competing->id.'/review', ['decision' => 'approve', 'confirmed' => true])
            ->assertUnprocessable()->assertJsonPath('message', 'The dispatch exceeds the remaining invoiced quantity for this catalog SKU.');
        $this->assertSame('pending', $competing->fresh()->status);
        $this->assertDatabaseCount('inventory_dispatch_releases', 1);

        $unlinked = $this->prepare($company, $owner, $product, $warehouse, 'issue', '1', ['destination' => 'Synthetic buyer']);
        $this->approve($company, $reviewer, $unlinked);
        $this->postJson('/inventory/movements/'.$unlinked->id.'/recognize-cost',
            ['invoice_number' => $wrong->number, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonPath('message', 'Choose an invoice that includes this catalog SKU.');
        $this->assertDatabaseCount('inventory_dispatch_releases', 1);
        $this->approve($company, $reviewer, $this->prepare($company, $owner, $product, $warehouse, 'return', '1', ['original_issue_id' => $first->id]));
        $this->approve($company, $reviewer, $competing);
        $this->assertDatabaseCount('inventory_dispatch_releases', 2);
        $this->assertSame([10000, 18000], DB::table('inventory_dispatch_releases')->where('business_document_id', $invoice->id)->orderBy('id')->pluck('cost_minor')->map(intval(...))->all());
        $this->assertSame(18000, app(InventoryAccountingSetup::class)->balance($company->id, $accounts['cost_of_sales_account_id']));
    }

    public function test_linked_repairs_keep_valued_stock_in_its_original_cost_pool_until_dispatch(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts] = $this->fixture();
        $product->update(['track_serials' => true]);
        $serials = [['serial_number' => 'VALUED-01'], ['serial_number' => 'VALUED-02'], ['serial_number' => 'VALUED-03']];
        $this->approve($company, $reviewer, $this->prepare($company, $owner, $product, $warehouse, 'opening', '3', ['serial_entries' => $serials]));
        $day = $company->localNow()->toDateString();
        app(JournalService::class)->post($company->id, $day, 'Synthetic stock at cost', [
            ['account_id' => $accounts['inventory_account_id'], 'debit_minor' => 38000],
            ['account_id' => $this->account($company, '3000'), 'credit_minor' => 38000],
        ], 'opening', userId: $owner->id);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'fifo'))->assertRedirect()->assertSessionHasNoErrors();
        $depot = Warehouse::create(['company_id' => $company->id, 'name' => 'Synthetic OEM depot', 'active' => true, 'repair_only' => true]);
        $serial = ['serial_entries' => [$serials[0]]];
        $sent = $this->prepare($company, $owner, $product, $warehouse, 'repair_send', '1', $serial + ['destination_warehouse_id' => $depot->id]);
        $this->approve($company, $reviewer, $sent);
        $this->assertSame([$product->id => 30000], app(InventoryAccountingSetup::class)->quantities($company->id));
        $movement = $this->prepare($company, $owner, $product, $depot, 'repair_return', '1', $serial
            + ['original_repair_id' => $sent->id, 'destination_warehouse_id' => $warehouse->id]);
        $this->approve($company, $reviewer, $movement);
        $this->assertDatabaseCount('inventory_valuations', 2);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame(38000, app(InventoryAccountingSetup::class)->balance($company->id, $accounts['inventory_account_id']));
        $this->assertDatabaseHas('inventory_serials', ['serial_number' => 'VALUED-01', 'last_operation_id' => $movement->id, 'warehouse_id' => $warehouse->id]);

        $issue = $this->prepare($company, $owner, $product, $warehouse, 'issue', '1', $serial + ['destination' => 'Synthetic delivery']);
        $this->approve($company, $reviewer, $issue);
        $this->assertEntry($issue, [$accounts['dispatched_account_id'] => 10000, $accounts['inventory_account_id'] => -10000]);
        $this->assertSame(28000, app(InventoryAccountingSetup::class)->balance($company->id, $accounts['inventory_account_id']));
    }

    public function test_stale_second_dispatch_item_rolls_back_first_stock_movement_and_cost_postings(): void
    {
        [$company, $owner, $reviewer, $first, $warehouse, $accounts] = $this->fixture();
        $second = Product::create(['company_id' => $company->id, 'sku' => 'SKU-SECOND', 'name' => 'Synthetic second stock item',
            'type' => 'product', 'track_stock' => true, 'active' => true]);
        $this->opening($company, $owner, $reviewer, $first, $warehouse, $accounts['inventory_account_id']);
        $this->opening($company, $owner, $reviewer, $second, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $activation = $this->activation($company, $first, $accounts, 'fifo');
        $activation['opening_lines'] = array_merge($activation['opening_lines'], $this->activation($company, $second, $accounts, 'fifo')['opening_lines']);
        $this->post('/inventory/accounting', $activation)->assertRedirect()->assertSessionHasNoErrors();
        $day = $company->localNow()->toDateString();
        $docs = app(DocumentService::class);
        $invoice = $docs->create($company->id, [
            'type' => 'invoice', 'issue_date' => $day, 'currency' => 'NGN', 'exchange_rate' => '1', 'contact_mode' => 'manual',
            'customer' => ['name' => 'Synthetic dispatch customer'],
            'lines' => [
                ['product_id' => $first->id, 'description' => $first->name, 'quantity' => '1', 'unit_price_minor' => 20000],
                ['product_id' => $second->id, 'description' => $second->name, 'quantity' => '1', 'unit_price_minor' => 21000],
            ],
        ], $owner->id);
        $docs->post($invoice, $owner->id);
        $this->post('/inventory/dispatches', [
            'warehouse_id' => $warehouse->id, 'movement_date' => $day, 'reference' => 'Synthetic invoice shipment', 'destination' => 'Synthetic Uyo address',
            'reason' => 'Dispatch the two items on the posted invoice.', 'invoice_number' => $invoice->number, 'confirmed' => true,
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['product_id' => $first->id, 'quantity' => '1'], ['product_id' => $second->id, 'quantity' => '1']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = InventoryDispatch::where('company_id', $company->id)->sole();
        $stale = $this->prepare($company, $owner, $second, $warehouse, 'issue', '1', [
            'business_document_id' => $invoice->id, 'destination' => 'Synthetic second-item delivery',
        ]);
        $this->approve($company, $reviewer, $stale);
        $journalCount = JournalEntry::where('company_id', $company->id)->count();
        $path = '/inventory/dispatches/'.$dispatch->id;
        $review = ['decision' => 'approve', 'confirmed' => true];
        $this->postJson($path.'/review', $review)->assertUnprocessable()->assertJsonPath(
            'message', 'The dispatch exceeds the remaining invoiced quantity for this catalog SKU.'
        );
        $this->assertSame(['pending', 'pending'], $dispatch->operations()->orderBy('id')->pluck('status')->all());
        $this->assertSame($journalCount, JournalEntry::where('company_id', $company->id)->count());
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertDatabaseCount('inventory_dispatch_releases', 1);
        $this->get($path.'/waybill')->assertNotFound();

        $this->approve($company, $reviewer, $this->prepare($company, $owner, $second, $warehouse, 'return', '1', ['original_issue_id' => $stale->id]));
        $this->post($path.'/review', $review)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['posted', 'posted'], $dispatch->operations()->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseCount('inventory_dispatch_releases', 3);
        $this->assertSame(20000, app(InventoryAccountingSetup::class)->balance($company->id, $accounts['cost_of_sales_account_id']));
        $this->get($path.'/waybill')->assertOk()->assertSee($invoice->number)->assertSee($first->sku)->assertSee($second->sku);
    }

    public function test_moving_average_exhausts_rounded_value_and_protected_accounts_require_the_stock_workflow(): void
    {
        [$company, $owner, $reviewer, $product, $warehouse, $accounts] = $this->fixture();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'weighted_average'))->assertRedirect()->assertSessionHasNoErrors();
        $day = $company->localNow()->toDateString();
        try {
            app(JournalService::class)->post($company->id, $day, 'Unsupported stock control adjustment', [
                ['account_id' => $accounts['inventory_account_id'], 'debit_minor' => 100],
                ['account_id' => $accounts['variance_account_id'], 'credit_minor' => 100],
            ], 'manual', userId: $owner->id);
            $this->fail('An ordinary journal must not bypass inventory review.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('through the reviewed Inventory', $error->getMessage());
        }
        $issue = $this->prepare($company, $owner, $product, $warehouse, 'adjust_out', '1');
        AccountingPeriod::where('company_id', $company->id)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->update(['status' => 'locked']);
        $this->useActor($company, $reviewer);
        $this->postJson('/inventory/movements/'.$issue->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->assertSame('pending', $issue->fresh()->status);
        $this->assertDatabaseCount('inventory_valuations', 2);
        AccountingPeriod::where('company_id', $company->id)->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->update(['status' => 'open']);
        $this->approve($company, $reviewer, $issue);
        $this->assertEntry($issue, [$accounts['inventory_account_id'] => -12667, $accounts['variance_account_id'] => 12667]);
        $last = $this->prepare($company, $owner, $product, $warehouse, 'adjust_out', '2');
        $this->approve($company, $reviewer, $last);
        $this->assertEntry($last, [$accounts['inventory_account_id'] => -25333, $accounts['variance_account_id'] => 25333]);
        $this->assertSame(['units' => 0, 'value' => 0], app(InventoryCostLedger::class)->totals($company->id, $product->id));
        $this->assertDatabaseCount('inventory_cost_lots', 0);
    }

    public static function returnCostMethods(): array
    {
        return ['FIFO' => ['fifo', 1000000], 'moving weighted average' => ['weighted_average', 506333]];
    }

    #[DataProvider('returnCostMethods')]
    public function test_unbilled_supplier_return_reconciles_original_accrual_and_current_carrying_value(string $method, int $carrying): void
    {
        Storage::fake('local');
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role] = $this->fixture();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, $method))->assertRedirect()->assertSessionHasNoErrors();
        [$order, $receipt] = $this->purchase($company, $owner, $reviewer, $role, $product);
        $source = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '3', [
            'purchase_receipt_line_id' => $receipt->id, 'receipt_exchange_rate' => '1000',
        ]);
        $this->approve($company, $reviewer, $source);
        $this->assertEntry($source, [$accounts['inventory_account_id'] => 3000000, $accounts['receipts_account_id'] => -3000000]);
        $this->useActor($company, $owner);
        $this->get('/inventory/products/'.$product->id)->assertInertia(fn ($page) => $page
            ->where('returnSources.0.id', $source->id)->where('returnSources.0.available_units', 30000));
        $return = $this->prepare($company, $owner, $product, $warehouse, 'supplier_return', '1', ['source_receipt_operation_id' => $source->id]);
        $review = '/inventory/movements/'.$return->id.'/review';
        $approval = ['decision' => 'approve', 'confirmed' => true];
        $this->postJson($review, $approval)->assertForbidden();
        $day = $company->localNow()->toDateString();
        $payload = [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'invoice_reference' => 'Supplier stock invoice',
            'exchange_rate' => '1000', 'invoice_total' => '32.25', 'invoice_tax' => '2.25', 'confirmed' => true,
            'lines' => [['receipt_line_id' => $receipt->id, 'quantity' => '3', 'unit_price' => '10.00']],
        ];
        $matcher = app(ProcurementBillMatcher::class);
        $conflict = $matcher->createBill($company, $owner, $order, $payload);
        $this->useActor($company, $reviewer);
        $this->postJson($review, $approval)->assertUnprocessable()->assertJsonPath('message',
            'Return only eligible unbilled stock. Active supplier bill matches or previous returns claim the remaining quantity.');
        $this->assertSame('pending', $return->fresh()->status);
        $this->assertSame(30000, $receipt->fresh()->confirmedUnits());
        app(DocumentLifecycleService::class)->cancelUnposted($conflict, $owner, 'Supplier withdrew the invoice for the full shipment.');
        $this->approve($company, $reviewer, $return);
        $this->postJson($review, $approval)->assertUnprocessable();
        $expected = [$accounts['inventory_account_id'] => -$carrying, $accounts['receipts_account_id'] => 1000000];
        if ($carrying !== 1000000) {
            $expected[$accounts['variance_account_id']] = $carrying - 1000000;
        }
        $this->assertEntry($return, $expected);
        $this->assertEntry($source, [$accounts['inventory_account_id'] => 3000000, $accounts['receipts_account_id'] => -3000000]);
        $this->assertSame(['units' => 50000, 'value' => 3038000 - $carrying], app(InventoryCostLedger::class)->totals($company->id, $product->id));
        $this->assertSame(20000, $receipt->fresh()->confirmedUnits());
        $this->assertDatabaseHas('inventory_valuations', ['inventory_operation_id' => $return->id, 'receipt_relief_minor' => 1000000, 'quantity_units' => -10000]);
        $this->get('/inventory/accounting')->assertInertia(fn ($page) => $page->where('reconciliation.1.expected_minor', 2000000)
            ->where('reconciliation.0.difference_minor', 0)->where('reconciliation.1.difference_minor', 0));

        $this->useActor($company, $owner);
        $this->postJson('/procurement/orders/'.$order->id.'/match', $payload + ['idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $payload['lines'][0]['quantity'] = '2';
        $bill = $matcher->createBill($company, $owner, $order, array_replace($payload, [
            'invoice_total' => '21.50', 'invoice_tax' => '1.50', 'invoice_reference' => 'Invoice for retained stock',
        ]));
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_bill_allocations', ['business_document_id' => $bill->id, 'quantity_units' => 20000, 'cleared_minor' => 2000000]);
        $this->get('/inventory/accounting')->assertInertia(fn ($page) => $page->where('reconciliation.1.expected_minor', 0)->where('reconciliation.1.difference_minor', 0));
        $this->get('/procurement/orders/'.$order->id)->assertInertia(fn ($page) => $page
            ->where('receiptLines.0.confirmed_units', 20000)->where('supplierReturns.0.id', $return->id));

        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $file = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);
        $rows = collect(iterator_to_array($inspector->rows($file, $inspector->inspect($file)['manifest'])));
        $movements = $rows->where('entity', 'inventory_operations')->pluck('record')->keyBy('number');
        $this->assertSame($movements[$source->number]['ref'], $movements[$return->number]['source_receipt_operation_id']);
        $this->assertSame(1000000, $rows->where('entity', 'inventory_valuations')->pluck('record')->firstWhere('kind', 'supplier_return')['receipt_relief_minor']);
    }

    #[DataProvider('returnCostMethods')]
    public function test_billed_supplier_credit_reserves_stock_and_posts_inventory_ap_and_vat_atomically(string $method, int $carrying): void
    {
        Storage::fake('local');
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role] = $this->fixture(creditReviewer: true);
        $day = $company->localNow()->toDateString();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, $method))->assertRedirect()->assertSessionHasNoErrors();
        [$order, $receipt] = $this->purchase($company, $owner, $reviewer, $role, $product);
        $source = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '3', [
            'purchase_receipt_line_id' => $receipt->id, 'receipt_exchange_rate' => '1000',
        ]);
        $this->approve($company, $reviewer, $source);
        $matcher = app(ProcurementBillMatcher::class);
        $invoice = ['posting_date' => $day, 'supplier_invoice_date' => $day, 'exchange_rate' => '950', 'invoice_reference' => 'CREDIT-FIXTURE-BILL',
            'invoice_total' => '32.25', 'invoice_tax' => '2.25', 'lines' => [['receipt_line_id' => $receipt->id, 'quantity' => '3', 'unit_price' => '10.00']]];
        $bill = $matcher->createBill($company, $owner, $order, $invoice);
        $this->useActor($company, $owner);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $originalJournal = JournalEntry::where('company_id', $company->id)->where('source_type', 'business_document')->where('source_id', $bill->id)->sole()->lines()->get()->toArray();

        $form = '/inventory/products/'.$product->id.'/movements';
        $payload = ['kind' => 'billed_supplier_return', 'source_receipt_operation_id' => $source->id, 'supplier_bill_number' => $bill->number,
            'quantity' => '1', 'warehouse_id' => $warehouse->id, 'movement_date' => $day, 'reference' => 'RETURN-REFERENCE',
            'reason' => 'Supplier accepted the returned goods.', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->get('/inventory/products/'.$product->id)->assertInertia(fn ($page) => $page->where('billedReturnSources.0.id', $source->id));
        $this->postJson($form, array_replace($payload, ['supplier_bill_number' => 'NOT-THE-BILL']))->assertUnprocessable();
        $this->post($form, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $return = InventoryOperation::where('kind', 'billed_supplier_return')->sole();
        $url = '/inventory/movements/'.$return->id;
        $decision = ['decision' => 'approve', 'confirmed' => true];
        $this->postJson($url.'/review', $decision)->assertForbidden();
        $this->useActor($company, $reviewer);
        $this->post($url.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('awaiting_credit', $return->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertSame(30000, $receipt->fresh()->confirmedUnits());
        $this->useActor($company, $owner);
        $this->postJson($form, array_replace($payload, ['kind' => 'issue', 'quantity' => '6', 'destination' => 'Synthetic destination',
            'idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $draft = ['issue_date' => $day, 'reference' => 'SUP-CREDIT-REFERENCE', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->post($url.'/supplier-credit', $draft)->assertRedirect()->assertSessionHasNoErrors();
        $credit = BusinessDocument::where('type', 'purchase_credit')->sole();
        $this->assertSame([$bill->id, $return->id, 1000, 75, 1075],
            [$credit->source_document_id, $credit->inventory_supplier_return_id, $credit->subtotal_minor, $credit->tax_minor, $credit->total_minor]);
        $this->post($url.'/supplier-credit', $draft)->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson($url.'/supplier-credit', array_replace($draft, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $creditUrl = '/documents/view/'.$credit->id;
        $approve = ['expected_revision' => $credit->draftRevision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($creditUrl.'/approve', $approve)->assertForbidden();
        $this->useActor($company, $reviewer);
        $this->postJson($creditUrl.'/post', ['expected_revision' => $credit->draftRevision()])->assertUnprocessable();
        $this->post($creditUrl.'/approve', $approve)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $credit->fresh()->status);
        $this->assertSame(30000, $receipt->fresh()->confirmedUnits());
        $this->assertDatabaseCount('journal_entries', 3);
        $post = ['expected_revision' => $credit->fresh()->draftRevision()];
        $this->useActor($company, $owner);
        $this->postJson($creditUrl.'/post', $post)->assertForbidden();
        $this->useActor($company, $reviewer);
        Account::whereKey($accounts['variance_account_id'])->update(['active' => false]);
        $this->postJson($creditUrl.'/post', $post)->assertUnprocessable();
        $this->assertSame('awaiting_credit', $return->fresh()->status);
        $this->assertSame('approved', $credit->fresh()->status);
        $this->assertSame(30000, $receipt->fresh()->confirmedUnits());
        $this->assertDatabaseMissing('stock_movements', ['inventory_operation_id' => $return->id]);
        $this->assertDatabaseMissing('inventory_valuations', ['inventory_operation_id' => $return->id]);
        Account::whereKey($accounts['variance_account_id'])->update(['active' => true]);
        $this->post($creditUrl.'/post', $post)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($creditUrl.'/post', $post)->assertUnprocessable();
        $this->assertSame('posted', $credit->fresh()->status);
        $this->assertSame('posted', $return->fresh()->status);
        $this->assertSame(2150, $bill->fresh()->balance_minor);
        $this->assertSame(20000, $receipt->fresh()->confirmedUnits());
        $this->assertSame(20000, $matcher->matchedQuantities($order)[$receipt->id]);
        $this->assertSame($originalJournal, JournalEntry::where('company_id', $company->id)->where('source_type', 'business_document')->where('source_id', $bill->id)->sole()->lines()->get()->toArray());
        $this->assertDocumentEntry($credit, [$this->account($company, '2000') => 1021250, $this->account($company, '1150') => -71250,
            $accounts['inventory_account_id'] => -$carrying, $accounts['variance_account_id'] => $carrying - 950000]);
        $this->assertSame(['units' => 50000, 'value' => 3038000 - $carrying], app(InventoryCostLedger::class)->totals($company->id, $product->id));
        $this->assertSame(JournalEntry::where('source_type', 'business_document')->where('source_id', $credit->id)->sole()->id,
            DB::table('inventory_valuations')->where('inventory_operation_id', $return->id)->value('journal_entry_id'));
        $this->get('/inventory/accounting')->assertInertia(fn ($page) => $page->where('reconciliation.0.difference_minor', 0)
            ->where('reconciliation.1.expected_minor', 0)->where('reconciliation.1.difference_minor', 0));

        $requestLine = $order->requisition->lines()->first();
        $replacement = app(ProcurementService::class)->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Supplier replacement',
            'lines' => [['line_id' => $requestLine->id, 'quantity' => '1']]])->lines()->sole();
        $replacementBill = $matcher->createBill($company, $owner, $order, array_replace($invoice, [
            'invoice_total' => '10.75', 'invoice_tax' => '0.75', 'invoice_reference' => 'Replacement invoice',
            'lines' => [['receipt_line_id' => $replacement->id, 'quantity' => '1', 'unit_price' => '10.00']],
        ]));
        $this->assertSame(1075, $replacementBill->total_minor);

        $cancelledReturn = $this->prepare($company, $owner, $product, $warehouse, 'billed_supplier_return', '1',
            ['source_receipt_operation_id' => $source->id, 'supplier_bill_number' => $bill->number]);
        $cancelledPath = '/inventory/movements/'.$cancelledReturn->id;
        $this->useActor($company, $reviewer);
        $this->post($cancelledPath.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->useActor($company, $owner);
        $this->post($cancelledPath.'/supplier-credit', array_replace($draft, [
            'reference' => 'SUPPLIER-CREDIT-CANCEL', 'idempotency_key' => (string) Str::uuid(),
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $cancelledCredit = BusinessDocument::where('inventory_supplier_return_id', $cancelledReturn->id)->sole();
        $decline = ['decision' => 'decline', 'note' => 'Supplier withdrew the second credit.', 'confirmed' => true];
        $this->useActor($company, $reviewer);
        $this->postJson($cancelledPath.'/review', $decline)->assertUnprocessable();
        app(DocumentLifecycleService::class)->cancelUnposted($cancelledCredit, $owner, 'Supplier withdrew the second credit.');
        $this->post($cancelledPath.'/review', $decline)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('rejected', $cancelledReturn->fresh()->status);
        $this->assertDatabaseMissing('inventory_valuations', ['inventory_operation_id' => $cancelledReturn->id]);
        $this->assertDatabaseCount('journal_entries', 4);

        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $file = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);
        $rows = collect(iterator_to_array($inspector->rows($file, $inspector->inspect($file)['manifest'])));
        $stock = $rows->where('entity', 'inventory_operations')->pluck('record')->firstWhere('number', $return->number);
        $document = $rows->where('entity', 'business_documents')->pluck('record')->firstWhere('number', $credit->number);
        $this->assertSame($stock['ref'], $document['inventory_supplier_return_id']);
        $this->assertNotNull($stock['supplier_bill_allocation_id']);
    }

    public static function billPaymentCases(): array
    {
        return ['fully settled bill' => [3225, 0, 1075], 'credit above remaining payable' => [2825, 400, 675]];
    }

    #[DataProvider('billPaymentCases')]
    public function test_settled_stock_return_recognizes_and_clears_supplier_recovery(int $paid, int $ap, int $receivable): void
    {
        Storage::fake('local');
        [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role] = $this->fixture(creditReviewer: true);
        $day = $company->localNow()->toDateString();
        $this->opening($company, $owner, $reviewer, $product, $warehouse, $accounts['inventory_account_id']);
        $this->useActor($company, $owner);
        $this->post('/inventory/accounting', $this->activation($company, $product, $accounts, 'fifo'))->assertRedirect()->assertSessionHasNoErrors();
        [$order, $receipt] = $this->purchase($company, $owner, $reviewer, $role, $product);
        $source = $this->prepare($company, $owner, $product, $warehouse, 'receipt', '3', [
            'purchase_receipt_line_id' => $receipt->id, 'receipt_exchange_rate' => '1000',
        ]);
        $this->approve($company, $reviewer, $source);
        $bill = app(ProcurementBillMatcher::class)->createBill($company, $owner, $order, [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'exchange_rate' => '950', 'invoice_reference' => 'PAID-STOCK-BILL',
            'invoice_total' => '32.25', 'invoice_tax' => '2.25', 'lines' => [['receipt_line_id' => $receipt->id, 'quantity' => '3', 'unit_price' => '10.00']],
        ]);
        app(DocumentService::class)->post($bill, $owner->id);
        $payment = app(PaymentService::class)->post($company->id, [
            'direction' => 'payment', 'payment_date' => $day, 'currency' => 'NGN', 'exchange_rate' => '1',
            'amount_minor' => $paid * 950, 'cash_account_id' => $this->account($company, '1000'), 'contact_id' => $bill->contact_id,
            'allocations' => [['document_id' => $bill->id, 'document_amount_minor' => $paid, 'payment_amount_minor' => $paid * 950]],
        ], $owner->id);
        $allocation = $payment->allocations()->sole()->toArray();
        $movement = $this->prepare($company, $owner, $product, $warehouse, 'billed_supplier_return', '1',
            ['source_receipt_operation_id' => $source->id, 'supplier_bill_number' => $bill->number]);
        $action = '/inventory/movements/'.$movement->id;
        $this->post($action.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $draft = ['issue_date' => $day, 'reference' => 'RECOVERY-CREDIT', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->useActor($company, $owner);
        $this->postJson($action.'/supplier-credit', $draft)->assertUnprocessable();
        $this->assertDatabaseCount('supplier_recoveries', 0);
        $account = Account::create(['company_id' => $company->id, 'code' => '1285', 'name' => 'Supplier recovery asset',
            'type' => 'asset', 'subtype' => 'other', 'normal_balance' => 'debit', 'active' => true]);
        $register = '/payments/supplier-recoveries';
        $policy = ['account_id' => $account->id, 'reference' => 'Finance recovery activation', 'confirmed' => true];
        $this->postJson($register.'/policy', array_replace($policy, ['account_id' => $this->account($company, '1250')]))->assertUnprocessable();
        $this->post($register.'/policy', $policy)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($action.'/supplier-credit', $draft)->assertRedirect()->assertSessionHasNoErrors();
        $credit = BusinessDocument::where('type', 'purchase_credit')->sole();
        $this->assertSame($receivable, $credit->metadata['supplier_recovery_plan']['recovery_minor']);
        $this->assertSame($ap, $credit->metadata['supplier_recovery_plan']['ap_minor']);
        $this->useActor($company, $reviewer);
        $creditPath = '/documents/view/'.$credit->id;
        $this->post($creditPath.'/approve', ['expected_revision' => $credit->draftRevision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($creditPath.'/post', ['expected_revision' => $credit->fresh()->draftRevision()])->assertRedirect()->assertSessionHasNoErrors();
        $recovery = SupplierRecovery::sole();
        $this->assertSame($receivable, $recovery->remaining_minor);
        $amounts = [$account->id => $receivable * 950, $this->account($company, '1150') => -71250,
            $accounts['inventory_account_id'] => -1000000, $accounts['variance_account_id'] => 50000];
        if ($ap) {
            $amounts[$this->account($company, '2000')] = $ap * 950;
        }
        $this->assertDocumentEntry($credit, $amounts);
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame(0, $bill->fresh()->balance_minor);
        $this->assertSame($allocation, $payment->allocations()->sole()->toArray());
        $this->get($register)->assertInertia(fn ($page) => $page->where('policy.outstanding', $receivable * 950)->where('policy.difference', 0));

        $bankAccount = Account::create(['company_id' => $company->id, 'code' => '1014', 'name' => 'USD bank ledger', 'type' => 'asset',
            'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'USD recovery bank', 'currency' => 'USD',
            'active' => true, 'ledger_account_id' => $bankAccount->id]);
        $next = app(DocumentService::class)->create($company->id, ['type' => 'bill', 'issue_date' => $day, 'currency' => 'USD', 'exchange_rate' => '1000',
            'contact_mode' => 'existing', 'contact_id' => $bill->contact_id, 'lines' => [['description' => 'Later supplier bill', 'quantity' => '1', 'unit_price_minor' => 1800]]], $owner->id);
        $next = app(DocumentService::class)->post($next, $owner->id);
        $path = $register.'/'.$recovery->id.'/settlements';
        $this->useActor($company, $owner);
        $base = ['settled_on' => $day, 'confirmed' => true];
        $refund = ['kind' => 'refund', 'bank_account_id' => (string) $bank->id, 'exchange_rate' => '1000',
            'amount' => '5.00', 'target_amount' => '5.00', 'reference' => 'USD-REFUND-58', 'idempotency_key' => (string) Str::uuid()] + $base;
        $this->post($path, $refund)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path, $refund)->assertHeader('X-Idempotent-Replay', 'true');
        $refundId = SupplierRecoverySettlement::sole()->id;
        $residual = $receivable - 500;
        $offset = ['kind' => 'offset', 'target_bill_id' => (string) $next->id, 'amount' => Money::toDecimal($residual),
            'target_amount' => Money::toDecimal($residual), 'reference' => 'CREDIT-ON-ACCOUNT-58', 'idempotency_key' => (string) Str::uuid()] + $base;
        $this->post($path, $offset)->assertRedirect()->assertSessionHasNoErrors();
        $stale = SupplierRecoverySettlement::where('kind', 'offset')->sole();
        $decision = ['decision' => 'approve', 'confirmed' => true];
        $this->postJson($path.'/'.$refundId.'/review', $decision)->assertForbidden();
        $this->useActor($company, $reviewer);
        $this->post($path.'/'.$refundId.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();
        $refundJournal = JournalEntry::where('source_type', 'supplier_recovery_settlement')->where('source_id', $refundId)->sole();
        $this->assertLines($refundJournal, [$bankAccount->id => 500000, $account->id => -475000, $this->account($company, '6900') => -25000]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $refundJournal->id, 'account_id' => $bankAccount->id,
            'native_currency' => 'USD', 'native_amount_minor' => 500]);
        $this->postJson($path.'/'.$stale->id.'/review', $decision)->assertUnprocessable();
        $this->post($path.'/'.$stale->id.'/review', ['decision' => 'decline', 'note' => 'Refresh the remaining balance.', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->useActor($company, $owner);
        $this->post($path, array_replace($offset, ['idempotency_key' => (string) Str::uuid()]))->assertRedirect()->assertSessionHasNoErrors();
        $latest = SupplierRecoverySettlement::latest('id')->firstOrFail();
        $this->useActor($company, $reviewer);
        $this->post($path.'/'.$latest->id.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertLines(JournalEntry::where('source_type', 'supplier_recovery_settlement')->where('source_id', $latest->id)->sole(),
            [$this->account($company, '2000') => $residual * 1000, $account->id => -$residual * 950, $this->account($company, '6900') => -$residual * 50]);
        $this->assertSame(1800 - $residual, $next->fresh()->balance_minor);
        $this->assertSame(0, $recovery->fresh()->remaining_minor);
        $this->assertDatabaseCount('payments', 1);
        $this->get($register)->assertInertia(fn ($page) => $page->where('policy.outstanding', 0)->where('policy.difference', 0));

        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $file = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);
        $rows = collect(iterator_to_array($inspector->rows($file, $inspector->inspect($file)['manifest'])));
        $claim = $rows->where('entity', 'supplier_recoveries')->first()['record'];
        $this->assertSame($claim['ref'], $rows->where('entity', 'supplier_recovery_settlements')->first()['record']['supplier_recovery_id']);
    }

    private function assertArchiveRejectsChangedNrv(string $path, int $valuation): void
    {
        $changed = dirname($path).'/changed-nrv.zip';
        $this->assertTrue(copy($path, $changed));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($changed));
        $entry = 'records/inventory_valuations.jsonl';
        $records = explode("\n", trim($zip->getFromName($entry)));
        foreach ($records as &$record) {
            $row = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
            if ($row['ref'] === 'inventory_valuations:'.$valuation) {
                $row['allowance_minor']++;
                $record = json_encode($row, JSON_THROW_ON_ERROR);
            }
        }
        unset($record);
        $data = implode("\n", $records)."\n";
        $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['files'] as &$file) {
            if ($file['path'] === $entry) {
                $file['bytes'] = strlen($data);
                $file['sha256'] = hash('sha256', $data);
            }
        }
        unset($file);
        $zip->addFromString($entry, $data);
        $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $manifest = app(PackageInspector::class)->inspect($changed)['manifest'];
        try {
            app(FinancialHistoryValidator::class)->check($changed, $manifest);
            $this->fail('Changed stock valuation passed financial inspection.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('does not reconcile to the recorded valuation basis', $error->getMessage());
        }
    }

    private function fixture(bool $creditReviewer = false): array
    {
        [$company, $owner] = $this->companyFixture();
        $roleService = app(RoleManagementService::class);
        $reviewer = User::create(['name' => 'Synthetic inventory accountant', 'username' => 'stock_'.Str::random(8), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(32), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $role = $roleService->save($company, $owner, ['name' => 'Synthetic stock review', 'slug' => 'stock_review', 'confirmed' => true,
            'permissions' => ['inventory.view', 'inventory.review', 'journals.post', 'accounting.view', 'procurement.approve', 'procurement.receive',
                ...($creditReviewer ? ['documents.view', 'documents.approve', 'documents.post', 'payments.view', 'payments.post'] : [])]]);
        $roleService->assign($company, $owner, $reviewer, [$role->id]);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'SKU-ACCOUNTING', 'name' => 'Synthetic interchangeable hardware',
            'type' => 'product', 'track_stock' => true, 'active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Uyo warehouse', 'active' => true]);
        $accounts = ['inventory_account_id' => $this->account($company, '1200'), 'cost_of_sales_account_id' => $this->account($company, '5000')];
        foreach ([
            'receipts_account_id' => ['2291', 'Unbilled receipts', 'liability', 'receipt_accrual', 'credit'],
            'dispatched_account_id' => ['1292', 'Goods awaiting sale', 'asset', 'dispatched_inventory', 'debit'],
            'variance_account_id' => ['6993', 'Inventory variances', 'expense', 'operating', 'debit'],
        ] as $key => [$code, $name, $type, $subtype, $normal]) {
            $accounts[$key] = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => $name, 'type' => $type,
                'subtype' => $subtype, 'normal_balance' => $normal, 'active' => true])->id;
        }

        return [$company, $owner, $reviewer, $product, $warehouse, $accounts, $role];
    }

    private function opening(Company $company, User $owner, User $reviewer, Product $product, Warehouse $warehouse, int $inventoryAccount): void
    {
        $count = $this->prepare($company, $owner, $product, $warehouse, 'opening', '3');
        $this->approve($company, $reviewer, $count);
        app(JournalService::class)->post($company->id, $company->localNow()->toDateString(), 'Verified synthetic opening GL balance', [
            ['account_id' => $inventoryAccount, 'debit_minor' => 38000],
            ['account_id' => $this->account($company, '3000'), 'credit_minor' => 38000],
        ], 'opening', userId: $owner->id);
    }

    private function activation(Company $company, Product $product, array $accounts, string $method): array
    {
        return $accounts + ['method' => $method, 'reference' => 'Synthetic approved inventory cutover', 'confirmed' => true, 'opening_lines' => [
            ['product_id' => $product->id, 'quantity' => '2', 'amount' => '200.00', 'received_on' => $company->localNow()->subDays(2)->toDateString()],
            ['product_id' => $product->id, 'quantity' => '1', 'amount' => '180.00', 'received_on' => $company->localNow()->subDay()->toDateString()],
        ]];
    }

    private function purchase(Company $company, User $owner, User $reviewer, $role, Product $product, ?Project $project = null): array
    {
        $procurement = app(ProcurementService::class);
        $procurement->setLimit($company, $owner, $role, 8000000);
        $supplier = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic foreign supplier', 'type' => 'supplier']);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $expense = $this->account($company, '6000');
        $request = $procurement->submit($company, $owner, ['supplier_id' => $supplier->id, 'project_id' => $project?->id, 'purpose' => 'Synthetic stock and delivery service',
            'currency' => 'USD', 'exchange_rate' => '1000', 'lines' => [
                ['description' => 'Synthetic stock', 'quantity' => '3', 'unit_price' => '10.00', 'product_id' => $product->id,
                    'tax_code_id' => $tax->id, 'account_id' => $expense],
                ['description' => 'Independent service charge', 'quantity' => '1', 'unit_price' => '5.00', 'account_id' => $expense],
            ]]);
        $procurement->review($company, $reviewer, $request, true, null);
        $order = $procurement->issue($company, $owner, $request);
        $lines = $request->lines()->get();
        $received = $procurement->receive($company, $reviewer, $order, ['received_on' => $company->localNow()->toDateString(),
            'reference' => 'Synthetic shipment', 'lines' => [['line_id' => $lines[0]->id, 'quantity' => '3'], ['line_id' => $lines[1]->id, 'quantity' => '1']]]);
        $receiptLines = $received->lines()->get();

        return [$order, $receiptLines[0], $receiptLines[1]];
    }

    private function prepare(Company $company, User $owner, Product $product, Warehouse $warehouse, string $kind, string $quantity, array $options = []): InventoryOperation
    {
        return app(InventoryStockService::class)->prepare($company, $owner, $product, $options + [
            'kind' => $kind, 'quantity' => $quantity, 'warehouse_id' => $warehouse->id, 'movement_date' => $company->localNow()->toDateString(),
            'reference' => 'Synthetic movement reference', 'reason' => 'Synthetic reviewed evidence for stock valuation.',
        ]);
    }

    private function approve(Company $company, User $reviewer, InventoryOperation $operation): void
    {
        $this->useActor($company, $reviewer);
        $this->post('/inventory/movements/'.$operation->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $operation->fresh()->status);
    }

    private function useActor(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }

    private function assertEntry(InventoryOperation $source, array $amounts): void
    {
        $this->assertLines(JournalEntry::where('company_id', $source->company_id)->where('source_type', 'inventory_operation')->where('source_id', $source->id)->sole(), $amounts);
    }

    private function assertDocumentEntry(BusinessDocument $source, array $amounts): void
    {
        $this->assertLines(JournalEntry::where('company_id', $source->company_id)->where('source_type', 'business_document')->where('source_id', $source->id)->sole(), $amounts);
    }

    private function assertLines(JournalEntry $journal, array $amounts): void
    {
        $lines = $journal->lines->mapWithKeys(fn ($line) => [$line->account_id => (int) $line->debit_minor - (int) $line->credit_minor])->all();
        ksort($lines);
        ksort($amounts);
        $this->assertSame($amounts, $lines);
    }
}

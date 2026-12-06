<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\InventoryDispatch;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Models\PurchaseReceiptCorrection;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProcurementService;
use App\Services\PurchaseCommitments;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class InventoryWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_repair_returns_require_the_original_stock_serial_and_keep_the_repair_location_out_of_dispatch_stock(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer] = $this->reviewer($company, $owner);
        [$item, $warehouse, $field] = $this->catalog($company, serials: true);
        $day = $company->localNow()->toDateString();
        $this->post('/inventory/warehouses', ['name' => 'Synthetic repair workshop', 'active' => true, 'repair_only' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $repair = Warehouse::where('company_id', $company->id)->where('repair_only', true)->sole();
        $this->putJson('/inventory/warehouses/'.$warehouse->id, ['name' => $warehouse->name, 'active' => true, 'repair_only' => true])
            ->assertUnprocessable();
        $a = ['serial_number' => 'REPAIR-A', 'license_reference' => 'Original licence reference', 'warranty_until' => '2028-12-22'];
        $b = ['serial_number' => 'REPAIR-B'];
        $c = ['serial_number' => 'REPAIR-C'];
        $opening = $this->prepare($item, $warehouse, $day, 'opening', '3', ['serial_entries' => [$a, $b, $c]]);
        $this->confirm($company, $reviewer, $opening);
        $this->asStockUser($company, $owner);
        $productPath = '/inventory/products/'.$item->id;
        $movements = $productPath.'/movements';
        $toRepair = ['destination_warehouse_id' => $repair->id, 'serial_entries' => [$a, $b], 'reference' => 'RMA-A-B'];
        $this->postJson($movements, $this->payload($warehouse, $day, 'transfer', '2', $toRepair))->assertUnprocessable();
        $first = $this->prepare($item, $warehouse, $day, 'repair_send', '2', $toRepair);
        $this->postJson($this->reviewUrl($first), ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->assertBalance($warehouse, $item, 30000);
        $this->assertBalance($repair, $item, 0);
        $this->confirm($company, $reviewer, $first);
        $this->asStockUser($company, $owner);
        $second = $this->prepare($item, $warehouse, $day, 'repair_send', '1', [
            'destination_warehouse_id' => $repair->id, 'serial_entries' => [$c], 'reference' => 'RMA-C',
        ]);
        $this->confirm($company, $reviewer, $second);
        $this->get('/inventory')->assertInertia(fn ($page) => $page->where('products.data.0.on_hand', fn ($units) => (int) $units === 0)
            ->where('products.data.0.in_repair', fn ($units) => (int) $units === 30000));
        $this->get($productPath.'?source='.$first->number)
            ->assertInertia(fn ($page) => $page->where('canPrepare', false));
        $this->asStockUser($company, $owner);
        $this->get($productPath.'?source='.$first->number)->assertInertia(fn ($page) => $page->has('repairs', 1)
            ->where('repairs.0.id', $first->id)->where('repairs.0.destination_warehouse_id', $repair->id)
            ->where('repairs.0.available_units', fn ($units) => (int) $units === 20000));
        $this->get('/inventory/dispatches')->assertInertia(fn ($page) => $page->has('warehouses', 2));
        $this->postJson($movements, $this->payload($repair, $day, 'issue', '1', ['serial_entries' => [$a], 'destination' => 'Synthetic customer']))
            ->assertUnprocessable();
        $this->putJson('/inventory/warehouses/'.$repair->id, ['name' => $repair->name, 'active' => false])->assertUnprocessable();

        $return = ['original_repair_id' => $first->id, 'destination_warehouse_id' => $field->id, 'serial_entries' => [$a]];
        $this->postJson($movements, $this->payload($repair, $day, 'repair_return', '1', ['serial_entries' => [$c]] + $return))->assertUnprocessable();
        $this->postJson($movements, $this->payload($repair, $day, 'repair_return', '1', [
            'original_repair_id' => $opening->id,
        ] + $return))->assertUnprocessable();
        $received = $this->prepare($item, $repair, $day, 'repair_return', '1', [
            'serial_entries' => [['serial_number' => 'repair-a', 'license_reference' => 'Spoofed replacement']],
        ] + $return);
        $duplicate = $this->prepare($item, $repair, $day, 'repair_return', '1', $return);
        $this->confirm($company, $reviewer, $received);
        $this->postJson($this->reviewUrl($duplicate), ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->assertSame('pending', $duplicate->fresh()->status);
        $this->get('/inventory/movements/'.$received->id)->assertInertia(fn ($page) => $page->where('originalRepair.id', $first->id)
            ->where('originalRepair.reference', 'RMA-A-B'));
        $this->assertBalance($warehouse, $item, 0);
        $this->assertBalance($repair, $item, 20000);
        $this->assertBalance($field, $item, 10000);
        $this->assertDatabaseHas('inventory_serials', ['serial_number' => 'REPAIR-A', 'warehouse_id' => $field->id,
            'last_operation_id' => $received->id, 'license_reference' => $a['license_reference'], 'warranty_until' => $a['warranty_until']]);
        $this->assertDatabaseHas('inventory_serials', ['serial_number' => 'REPAIR-B', 'warehouse_id' => $repair->id, 'last_operation_id' => $first->id]);
        $this->assertDatabaseCount('journal_entries', 0);

        $this->asStockUser($company, $owner);
        $this->get($productPath.'?source='.$first->number)->assertInertia(fn ($page) => $page
            ->where('repairs.0.available_units', fn ($units) => (int) $units === 10000));
        $this->get('/inventory')->assertInertia(fn ($page) => $page->where('products.data.0.on_hand', fn ($units) => (int) $units === 10000)
            ->where('products.data.0.in_repair', fn ($units) => (int) $units === 20000));
        Storage::fake('local');
        $archive = app(CompanyExport::class)->create($company, $owner, 'company');
        $archivePath = app(PrivateArtifacts::class)->absolute($archive);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archivePath)['manifest'];
        $rows = collect(iterator_to_array($inspector->rows($archivePath, $manifest)));
        $operations = $rows->where('entity', 'inventory_operations');
        $originRef = $operations->firstWhere('record.number', $first->number)['record']['ref'];
        $this->assertSame($originRef, $operations->firstWhere('record.number', $received->number)['record']['original_repair_id']);
        [$other, $outsider] = $this->companyFixture();
        $this->asStockUser($other, $outsider);
        $this->get('/inventory/movements/'.$received->id)->assertNotFound();
    }

    public function test_multi_item_dispatch_is_reviewed_as_one_delivery_and_prints_each_original_stock_line(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer] = $this->reviewer($company, $owner);
        [$switch, $warehouse] = $this->catalog($company, serials: true);
        $cable = Product::create(['company_id' => $company->id, 'sku' => 'CAT6-QA', 'name' => 'Synthetic Ethernet cable',
            'type' => 'product', 'track_stock' => true, 'active' => true]);
        $day = $company->localNow()->toDateString();
        $serial = ['serial_entries' => [['serial_number' => 'DISPATCH-SERIAL-01']]];
        $this->confirm($company, $reviewer, $this->prepare($switch, $warehouse, $day, 'opening', '1', $serial));
        $this->asStockUser($company, $owner);
        $this->confirm($company, $reviewer, $this->prepare($cable, $warehouse, $day, 'opening', '12.5'));
        $this->asStockUser($company, $owner);
        $base = '/inventory/dispatches';
        $data = $this->payload($warehouse, $day, 'issue', '1', ['destination' => 'Synthetic Uyo customer site', 'items' => [
            ['product_id' => $switch->id, 'quantity' => '1'] + $serial,
            ['product_id' => $cable->id, 'quantity' => '2.25'],
        ]]);
        $invalid = $data;
        $invalid['items'][1]['quantity'] = '13';
        $this->postJson($base, $invalid)->assertUnprocessable();
        $this->assertDatabaseCount('inventory_dispatches', 0);
        $this->assertDatabaseCount('inventory_operations', 2);
        $invalid['items'][1]['product_id'] = $switch->id;
        $this->postJson($base, $invalid)->assertUnprocessable()->assertJsonValidationErrors('items.1.product_id');

        $data['idempotency_key'] = (string) Str::uuid();
        $redirect = $this->post($base, $data)->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = InventoryDispatch::where('company_id', $company->id)->sole();
        $path = $base.'/'.$dispatch->id;
        $redirect->assertRedirect($path);
        $this->post($base, $data)->assertRedirect($path)->assertHeader('X-Idempotent-Replay', 'true');
        [$switchLine, $cableLine] = $dispatch->operations()->orderBy('id')->get()->all();
        $this->get($base)->assertInertia(fn ($page) => $page->where('dispatches.data.0.number', $dispatch->number)
            ->where('dispatches.data.0.status', 'pending'));
        $this->get($path)->assertInertia(fn ($page) => $page->where('canReview', false)->has('items', 2));
        $this->get($path.'/waybill')->assertNotFound();
        $review = ['decision' => 'approve', 'confirmed' => true];
        $this->postJson($path.'/review', $review)->assertForbidden();

        $this->asStockUser($company, $reviewer);
        $this->get($path)->assertInertia(fn ($page) => $page->where('canReview', true));
        $this->get('/inventory/movements/'.$switchLine->id)->assertInertia(fn ($page) => $page
            ->where('canReview', false)->where('operation.inventory_dispatch_id', $dispatch->id));
        $this->postJson($this->reviewUrl($switchLine), $review)->assertForbidden();
        $this->post($path.'/review', $review)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/review', $review)->assertUnprocessable();
        $this->assertBalance($warehouse, $switch, 0);
        $this->assertBalance($warehouse, $cable, 102500);
        $this->assertDatabaseHas('inventory_serials', ['last_operation_id' => $switchLine->id,
            'warehouse_id' => null, 'serial_number' => 'DISPATCH-SERIAL-01']);
        $this->assertDatabaseHas('stock_movements', ['inventory_operation_id' => $cableLine->id, 'quantity_units' => -22500]);
        $this->get($path.'/waybill')->assertOk()->assertSee($dispatch->number)->assertSee($switch->sku)
            ->assertSee($cable->sku)->assertSee('2.25')->assertSee('DISPATCH-SERIAL-01')->assertSee('Received by and date');
        $this->get('/inventory/movements/'.$cableLine->id.'/waybill')->assertRedirect($path.'/waybill');

        $this->asStockUser($company, $owner);
        Storage::fake('local');
        $archive = app(CompanyExport::class)->create($company, $owner, 'company');
        $archivePath = app(PrivateArtifacts::class)->absolute($archive);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archivePath)['manifest'];
        $rows = collect(iterator_to_array($inspector->rows($archivePath, $manifest)));
        $header = $rows->firstWhere('entity', 'inventory_dispatches')['record'];
        $this->assertSame($dispatch->number, $header['number']);
        $this->assertCount(2, $rows->where('entity', 'inventory_operations')->where('record.inventory_dispatch_id', $header['ref']));
        [$other, $outsider] = $this->companyFixture();
        $this->asStockUser($other, $outsider);
        $this->get($path)->assertNotFound();
        $this->get($path.'/waybill')->assertNotFound();
        $this->postJson($path.'/review', $review)->assertNotFound();
    }

    public function test_confirmed_procurement_units_can_be_transferred_dispatched_and_returned_with_serial_evidence(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer, $role] = $this->reviewer($company, $owner, procurement: true);
        [$product, $main, $field] = $this->catalog($company, serials: true);
        $day = $company->localNow()->toDateString();
        $stock = '/inventory/products/'.$product->id;
        $purchase = app(ProcurementService::class);
        $supplier = Contact::create(['company_id' => $company->id, 'type' => 'supplier', 'name' => 'Synthetic hardware supplier']);
        $purchase->setLimit($company, $owner, $role, 500000);
        $orderRequest = $purchase->submit($company, $owner, ['supplier_id' => $supplier->id,
            'purpose' => 'Synthetic switch replacement', 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['product_id' => $product->id, 'description' => $product->name, 'quantity' => '2', 'unit_price' => '100.00',
                'account_id' => Account::where('company_id', $company->id)->where('code', '6000')->sole()->id]]]);
        $purchase->review($company, $reviewer, $orderRequest, true, null);
        $order = $purchase->issue($company, $owner, $orderRequest);
        $receipt = $purchase->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Courier ticket 09',
            'lines' => [['line_id' => $orderRequest->lines()->sole()->id, 'quantity' => '2']]]);
        $receiptLine = $receipt->lines()->sole();
        $this->get($stock)->assertInertia(fn ($page) => $page->where('receipts.0.id', $receiptLine->id));

        $built = $this->prepare($product, $main, $day, 'receipt', '2', [
            'purchase_receipt_line_id' => $receiptLine->id,
            'serial_entries' => [
                ['serial_number' => 'TSL-SERIAL-01', 'warranty_until' => '2028-04-01', 'license_reference' => 'Entitlement purchase 12'],
                ['serial_number' => 'TSL-SERIAL-02'],
            ],
        ]);
        $competing = $this->prepare($product, $field, $day, 'receipt', '1', [
            'purchase_receipt_line_id' => $receiptLine->id, 'serial_entries' => [['serial_number' => 'TSL-SERIAL-03']],
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->postJson($this->reviewUrl($built), ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->confirm($company, $reviewer, $built);
        $this->assertBalance($main, $product, 20000);
        $this->postJson($this->reviewUrl($competing), ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable()
            ->assertJsonPath('message', 'Choose unused quantities from a confirmed purchase receipt for this product dated on or before the movement.');

        $this->asStockUser($company, $owner);
        $this->postJson($stock.'/movements', $this->payload($main, $day, 'adjust_in', '1', ['serial_entries' => [['serial_number' => 'tsl-serial-01']]]))
            ->assertUnprocessable();
        $move = $this->prepare($product, $main, $day, 'transfer', '1', [
            'destination_warehouse_id' => $field->id, 'serial_entries' => [['serial_number' => 'TSL-SERIAL-01']],
        ]);
        $this->confirm($company, $reviewer, $move);
        $this->postJson($this->reviewUrl($move), ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->assertBalance($main, $product, 10000);
        $this->assertBalance($field, $product, 10000);
        $this->assertDatabaseHas('inventory_serials', ['warehouse_id' => $field->id, 'serial_number' => 'TSL-SERIAL-01',
            'license_reference' => 'Entitlement purchase 12', 'warranty_until' => '2028-04-01']);

        $this->asStockUser($company, $owner);
        $dispatch = $this->prepare($product, $field, $day, 'issue', '1', [
            'destination' => 'Synthetic Akwa Ibom service centre', 'serial_entries' => [['serial_number' => 'TSL-SERIAL-01']],
        ]);
        $waybill = '/inventory/movements/'.$dispatch->id.'/waybill';
        $this->get($waybill)->assertNotFound();
        $this->confirm($company, $reviewer, $dispatch);
        $this->get($waybill)->assertOk()->assertSee('Delivery waybill')->assertSee($dispatch->number)
            ->assertSee('Synthetic Akwa Ibom service centre')->assertSee('TSL-SERIAL-01')->assertDontSee('Entitlement purchase 12');
        $this->assertBalance($field, $product, 0);
        $this->assertDatabaseHas('inventory_serials', ['serial_number' => 'TSL-SERIAL-01', 'warehouse_id' => null, 'last_operation_id' => $dispatch->id]);

        $this->asStockUser($company, $owner);
        $returned = $this->prepare($product, $field, $day, 'return', '1', [
            'original_issue_id' => $dispatch->id, 'serial_entries' => [['serial_number' => 'TSL-SERIAL-01']],
        ]);
        $this->confirm($company, $reviewer, $returned);
        $this->assertBalance($field, $product, 10000);
        $this->assertDatabaseHas('inventory_serials', ['serial_number' => 'TSL-SERIAL-01', 'warehouse_id' => $field->id, 'last_operation_id' => $returned->id]);
        $this->assertDatabaseHas('audit_events', ['event' => 'inventory.movement_confirmed', 'auditable_id' => $returned->id, 'user_id' => $reviewer->id]);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('purchase_bill_matches', 0);

        $this->asStockUser($company, $owner);
        Storage::fake('local');
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($export);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($path)['manifest'];
        $rows = collect(iterator_to_array($inspector->rows($path, $manifest)));
        $this->assertCount(5, $rows->where('entity', 'inventory_operations'));
        $this->assertCount(5, $rows->where('entity', 'stock_movements'));
        $this->assertCount(2, $rows->where('entity', 'inventory_serials'));
        $this->assertSame(20000, $rows->firstWhere('entity', 'stock_movements')['record']['quantity_units']);
    }

    public function test_count_approval_preserves_legacy_data_rechecks_availability_and_retains_fractional_precision(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer] = $this->reviewer($company, $owner);
        [$product, $main] = $this->catalog($company);
        $day = $company->localNow()->toDateString();
        $stock = '/inventory/products/'.$product->id;
        $legacyId = DB::table('stock_movements')->insertGetId([
            'company_id' => $company->id, 'product_id' => $product->id, 'warehouse_id' => $main->id, 'quantity' => '9.0000',
            'unit_cost_minor' => 1300, 'type' => 'external_opening', 'movement_date' => $day,
        ]);
        $this->get($stock)->assertInertia(fn ($page) => $page->where('legacy.0', $main->id));
        $this->get('/inventory')->assertInertia(fn ($page) => $page->where('products.data.0.legacy_unreconciled', 1));
        $this->postJson($stock.'/movements', $this->payload($main, $day, 'adjust_in', '1'))->assertUnprocessable()
            ->assertJsonPath('message', 'Reconcile the legacy stock and confirm an opening count for this warehouse first.');
        $opening = $this->prepare($product, $main, $day, 'opening', '2.2501');
        $this->putJson('/inventory/warehouses/'.$main->id, ['name' => $main->name, 'active' => false])->assertUnprocessable();
        $this->confirm($company, $reviewer, $opening);
        $this->assertBalance($main, $product, 22501);
        $this->get('/inventory')->assertInertia(fn ($page) => $page->where('products.data.0.legacy_unreconciled', null));
        $this->assertDatabaseHas('stock_movements', ['id' => $legacyId, 'unit_cost_minor' => 1300, 'type' => 'external_opening', 'inventory_operation_id' => null]);

        $this->asStockUser($company, $owner);
        $this->postJson($stock.'/movements', $this->payload($main, $day, 'opening', '1'))->assertUnprocessable();
        $this->postJson($stock.'/movements', $this->payload($main, $day, 'adjust_out', '2.2502'))->assertUnprocessable();
        $this->postJson($stock.'/movements', $this->payload($main, $company->localNow()->subDay()->toDateString(), 'adjust_in', '1'))
            ->assertUnprocessable()->assertJsonPath('message', 'Use a date on or after the most recent confirmed movement in the affected warehouses.');
        $first = $this->prepare($product, $main, $day, 'adjust_out', '1.1251');
        $second = $this->prepare($product, $main, $day, 'adjust_out', '1.1251');
        $this->confirm($company, $reviewer, $first);
        $this->postJson($this->reviewUrl($second), ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable()
            ->assertJsonPath('message', 'The confirmed stock on hand is too low for this movement.');
        $this->post($this->reviewUrl($second), ['decision' => 'decline', 'note' => 'Already removed in the other count.', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('rejected', $second->fresh()->status);
        $this->assertBalance($main, $product, 11250);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_catalog_and_movements_are_tenant_scoped_and_limited_reviewers_have_a_working_landing_page(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer] = $this->reviewer($company, $owner);
        [$product, $warehouse] = $this->catalog($company);
        $this->get('/inventory?q=sw-qa')->assertInertia(fn ($page) => $page->where('products.data.0.id', $product->id));
        $this->get('/inventory?q=fake-sku')->assertInertia(fn ($page) => $page->has('products.data', 0));
        $movement = $this->prepare($product, $warehouse, $company->localNow()->toDateString(), 'opening', '0');
        $this->post('/logout')->assertRedirect();
        $this->post('/login', ['login' => $reviewer->username, 'password' => 'synthetic-inventory-login-only'])->assertRedirect('/inventory');
        $this->get('/inventory')->assertOk();
        $this->get('/dashboard')->assertForbidden();
        $this->postJson('/inventory/warehouses', ['name' => 'No permission', 'active' => true])->assertForbidden();
        $this->postJson('/inventory/products/'.$product->id.'/movements', $this->payload($warehouse, $company->localNow()->toDateString(), 'opening', '0'))->assertForbidden();
        $this->confirm($company, $reviewer, $movement);
        [$other] = $this->companyFixture();
        $this->get('/inventory/products/'.$product->id)->assertNotFound();
        $this->postJson($this->reviewUrl($movement), ['decision' => 'approve', 'confirmed' => true])->assertNotFound();
        $this->putJson('/inventory/warehouses/'.$warehouse->id, ['name' => 'Foreign warehouse', 'active' => false])->assertNotFound();
        $this->postJson('/inventory/products/'.$product->id.'/movements', $this->payload($warehouse, $other->localNow()->toDateString(), 'opening', '1'))->assertNotFound();
    }

    private function catalog(Company $company, bool $serials = false): array
    {
        $this->post('/inventory/warehouses', ['name' => 'Uyo warehouse', 'active' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/inventory/warehouses', ['name' => 'Field store', 'active' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/inventory/products', ['sku' => 'sw-qa', 'name' => 'Synthetic managed switch', 'type' => 'product', 'active' => true,
            'track_stock' => true, 'track_serials' => $serials, 'reorder_level' => '2'])->assertRedirect()->assertSessionHasNoErrors();
        $item = Product::where('company_id', $company->id)->sole();
        $this->assertSame('SW-QA', $item->sku);
        $this->assertSame(20000, $item->reorder_units);

        return [$item, Warehouse::where('company_id', $company->id)->where('name', 'Uyo warehouse')->sole(),
            Warehouse::where('company_id', $company->id)->where('name', 'Field store')->sole()];
    }

    private function reviewer(Company $company, User $owner, bool $procurement = false): array
    {
        $roles = app(RoleManagementService::class);
        $permissions = ['inventory.view', 'inventory.review'];
        if ($procurement) {
            $permissions = [...$permissions, 'procurement.view', 'procurement.approve', 'procurement.receive'];
        }
        $role = $roles->save($company, $owner, ['name' => 'Synthetic stock reviewer', 'slug' => 'inventory_review', 'permissions' => $permissions, 'confirmed' => true]);
        $actor = User::create(['name' => 'Synthetic Warehouse Reviewer', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'synthetic-inventory-login-only', 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $roles->assign($company, $owner, $actor, [$role->id]);

        return [$actor, $role];
    }

    public function test_receipt_correction_preserves_posted_warehouse_quantities_and_blocks_stale_stock_claims(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$receiver, $role] = $this->reviewer($company, $owner, procurement: true);
        [$product, $warehouse] = $this->catalog($company);
        $day = $company->localNow()->toDateString();
        $purchase = app(ProcurementService::class);
        $supplier = Contact::create(['company_id' => $company->id, 'type' => 'supplier', 'name' => 'Synthetic warehouse vendor']);
        $purchase->setLimit($company, $owner, $role, 500000);
        $request = $purchase->submit($company, $owner, ['supplier_id' => $supplier->id,
            'purpose' => 'Stock order with short delivery', 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['product_id' => $product->id, 'description' => $product->name, 'quantity' => '5', 'unit_price' => '100.00',
                'account_id' => Account::where('company_id', $company->id)->where('code', '6000')->sole()->id]]]);
        $purchase->review($company, $receiver, $request, true, null);
        $order = $purchase->issue($company, $owner, $request);
        $line = $request->lines()->sole();
        $receipt = $purchase->receive($company, $receiver, $order, ['received_on' => $day, 'reference' => 'Courier stock note',
            'lines' => [['line_id' => $line->id, 'quantity' => '5']]])->lines()->sole();
        $details = ['purchase_receipt_line_id' => $receipt->id];
        $posted = $this->prepare($product, $warehouse, $day, 'receipt', '2', $details);
        $stale = $this->prepare($product, $warehouse, $day, 'receipt', '2', $details);
        $this->confirm($company, $receiver, $posted);

        $corrections = '/procurement/orders/'.$order->id.'/receipt-corrections';
        $base = ['line_id' => $receipt->id, 'reference' => 'Short shipment C9', 'reason' => 'Delivery proof confirms fewer units than originally logged.',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($corrections, ['quantity' => '4'] + $base)->assertUnprocessable();
        $this->post($corrections, ['quantity' => '2'] + $base)->assertRedirect()->assertSessionHasNoErrors();
        $record = PurchaseReceiptCorrection::sole();
        $this->asStockUser($company, $owner);
        $this->post($corrections.'/'.$record->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/inventory/products/'.$product->id)->assertInertia(fn ($page) => $page->where('receipts.0.available_units', fn ($units) => (int) $units === 10000));
        $this->asStockUser($company, $receiver);
        $this->postJson($this->reviewUrl($stale), ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->assertBalance($warehouse, $product, 20000);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->post('/procurement/orders/'.$order->id.'/receive', ['received_on' => $day, 'reference' => 'Replacement shipment',
            'lines' => [['line_id' => $line->id, 'quantity' => '2']], 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(50000, (int) $purchase->receivedQuantities($order)[$line->id]);
    }

    public function test_physical_supplier_return_checks_serial_origin_and_retains_the_historical_closed_order(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$receiver, $role] = $this->reviewer($company, $owner, procurement: true);
        [$product, $warehouse, $otherWarehouse] = $this->catalog($company, serials: true);
        $day = $company->localNow()->toDateString();
        $opening = $this->prepare($product, $warehouse, $day, 'opening', '1', ['serial_entries' => [['serial_number' => 'FROM-OPENING']]]);
        $this->confirm($company, $receiver, $opening);
        $purchase = app(ProcurementService::class);
        $supplier = Contact::create(['company_id' => $company->id, 'type' => 'supplier', 'name' => 'Synthetic RMA vendor']);
        $purchase->setLimit($company, $owner, $role, 100000);
        $request = $purchase->submit($company, $owner, ['supplier_id' => $supplier->id, 'purpose' => 'Serial return and order history',
            'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['product_id' => $product->id, 'description' => $product->name, 'quantity' => '1', 'unit_price' => '100.00',
                'account_id' => Account::where('company_id', $company->id)->where('code', '6000')->sole()->id]]]);
        $purchase->review($company, $receiver, $request, true, null);
        $order = $purchase->issue($company, $owner, $request);
        $receipt = $purchase->receive($company, $receiver, $order, ['received_on' => $day, 'reference' => 'Serial shipment',
            'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '1']]])->lines()->sole();
        $this->asStockUser($company, $owner);
        $original = $this->prepare($product, $warehouse, $day, 'receipt', '1', ['purchase_receipt_line_id' => $receipt->id,
            'serial_entries' => [['serial_number' => 'FROM-SUPPLIER', 'license_reference' => 'RMA-CATALOGUE-REF']]]);
        $this->confirm($company, $receiver, $original);
        $purchase->close($company, $owner, $order, 'Supplier fulfilled the only outstanding shipment.');
        $this->assertSame(10000, app(PurchaseCommitments::class)->position($company, $day, ['id' => $request->id])['open_order_minor']);
        $this->travel(2)->days();
        $later = $company->localNow()->toDateString();
        $this->asStockUser($company, $owner);
        $invalid = $this->payload($warehouse, $later, 'supplier_return', '1', ['source_receipt_operation_id' => $original->id,
            'serial_entries' => [['serial_number' => 'FROM-OPENING']]]);
        $this->postJson('/inventory/products/'.$product->id.'/movements', $invalid)->assertUnprocessable()->assertJsonPath('message',
            'Every returned serial must come from the selected warehouse receipt.');
        $transfer = $this->prepare($product, $warehouse, $later, 'transfer', '1',
            ['destination_warehouse_id' => $otherWarehouse->id, 'serial_entries' => [['serial_number' => 'FROM-SUPPLIER']]]);
        $this->confirm($company, $receiver, $transfer);
        $this->asStockUser($company, $owner);
        $returned = $this->prepare($product, $otherWarehouse, $later, 'supplier_return', '1', ['source_receipt_operation_id' => $original->id,
            'serial_entries' => [['serial_number' => 'FROM-SUPPLIER']], 'purchase_receipt_line_id' => 999999]);
        $this->confirm($company, $receiver, $returned);
        $this->assertSame(0, $receipt->fresh()->confirmedUnits());
        $this->assertSame($receipt->id, $returned->fresh()->purchase_receipt_line_id);
        $this->assertBalance($warehouse, $product, 10000);
        $this->assertBalance($otherWarehouse, $product, 0);
        $this->assertDatabaseHas('inventory_serials', ['serial_number' => 'FROM-SUPPLIER', 'warehouse_id' => null,
            'last_operation_id' => $returned->id, 'license_reference' => 'RMA-CATALOGUE-REF']);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertSame(10000, app(PurchaseCommitments::class)->position($company, $day, ['id' => $request->id])['open_order_minor']);
        $this->assertSame(0, app(PurchaseCommitments::class)->position($company, $later, ['id' => $request->id])['open_order_minor']);
    }

    private function prepare(Product $product, Warehouse $warehouse, string $day, string $kind, string $quantity, array $details = []): InventoryOperation
    {
        $uri = '/inventory/products/'.$product->id.'/movements';
        $payload = $this->payload($warehouse, $day, $kind, $quantity, $details);
        $response = $this->post($uri, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($uri, $payload)->assertRedirect($response->headers->get('Location'))->assertHeader('X-Idempotent-Replay', 'true');

        return InventoryOperation::where('company_id', $product->company_id)->latest('id')->firstOrFail();
    }

    private function payload(Warehouse $warehouse, string $day, string $kind, string $quantity, array $details = []): array
    {
        return $details + ['kind' => $kind, 'quantity' => $quantity, 'warehouse_id' => $warehouse->id, 'movement_date' => $day,
            'reference' => 'Synthetic source ticket', 'reason' => 'Verified synthetic inventory movement.',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function reviewUrl(InventoryOperation $operation): string
    {
        return '/inventory/movements/'.$operation->id.'/review';
    }

    private function confirm(Company $company, User $reviewer, InventoryOperation $operation): void
    {
        $this->asStockUser($company, $reviewer);
        $this->post($this->reviewUrl($operation), ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $operation->fresh()->status);
    }

    private function asStockUser(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function assertBalance(Warehouse $warehouse, Product $product, int $units): void
    {
        $this->assertSame($units, (int) DB::table('stock_movements')->where('company_id', $product->company_id)
            ->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->sum('quantity_units'));
    }
}

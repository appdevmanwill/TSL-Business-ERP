<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\PurchaseBillMatch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptCorrection;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentService;
use App\Services\Money;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\FinancialHistoryValidator;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProcurementBillMatcher;
use App\Services\ProcurementService;
use App\Services\PurchaseCommitments;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;
use ZipArchive;

final class ProcurementWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_consolidated_credit_retains_posted_foreign_line_values_and_separately_records_rounding(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '100.00');
        $day = $company->localNow()->toDateString();
        $expense = $this->account($company, '6000')->id;
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $procurement = app(ProcurementService::class);
        $orders = $deliveries = [];
        foreach (['First foreign service', 'Second foreign service'] as $description) {
            $request = $procurement->submit($company, $owner, ['supplier_id' => $supplier->id, 'purpose' => $description,
                'currency' => 'USD', 'exchange_rate' => '1.3333', 'lines' => [['description' => $description,
                    'quantity' => '1', 'unit_price' => '1.00', 'tax_code_id' => $tax->id, 'account_id' => $expense]]]);
            $procurement->review($company, $reviewer, $request, true, null);
            $order = $procurement->issue($company, $owner, $request);
            $orders[] = $order->id;
            $deliveries[] = $procurement->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Approved foreign services',
                'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '1']]])->lines()->sole();
        }
        $bill = app(ProcurementBillMatcher::class)->createForOrders($company, $owner, $orders, ['posting_date' => $day,
            'supplier_invoice_date' => $day, 'invoice_reference' => 'Synthetic foreign multi-order bill', 'exchange_rate' => '1.3333',
            'invoice_total' => '2.16', 'invoice_tax' => '0.16', 'lines' => array_map(fn ($line) => [
                'receipt_line_id' => $line->id, 'quantity' => '1', 'unit_price' => '1.00',
            ], $deliveries)]);
        $this->useAccount($company, $owner);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(288, $bill->fresh()->metadata['base_total_minor']);
        $original = $bill->lines()->firstOrFail();
        $credit = app(DocumentService::class)->create($company->id, ['type' => 'purchase_credit', 'source_document_id' => $bill->id,
            'issue_date' => $day, 'reference' => 'Synthetic partial price credit',
            'lines' => [['source_line_id' => $original->id, 'unit_price_minor' => 5]]], $owner->id);
        $this->assertSame([5, 0, 5], [$credit->subtotal_minor, $credit->tax_minor, $credit->total_minor]);
        $this->post('/documents/view/'.$credit->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $journal = JournalEntry::where('source_type', 'business_document')->where('source_id', $credit->id)->sole();
        foreach (['2000' => [7, 0], '6000' => [0, 7], '1150' => [0, 1], '6900' => [1, 0]] as $code => [$debit, $amount]) {
            $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $this->account($company, $code)->id,
                'debit_minor' => $debit, 'credit_minor' => $amount]);
        }
        $this->assertSame(281, $bill->fresh()->metadata['base_balance_minor']);
    }

    public function test_one_supplier_bill_matches_deliveries_against_two_independently_approved_orders(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '1200.00');
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $day = $company->localNow()->toDateString();
        $procurement = app(ProcurementService::class);
        $orders = $deliveries = [];
        foreach (['First service', 'Second service'] as $description) {
            $request = $procurement->submit($company, $owner, ['supplier_id' => $supplier->id, 'purpose' => $description,
                'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => $description, 'quantity' => '10',
                    'unit_price' => '100.00', 'tax_code_id' => $tax->id, 'account_id' => $this->account($company, '6000')->id]]]);
            $procurement->review($company, $reviewer, $request, true, null);
            $order = $procurement->issue($company, $owner, $request);
            $received = $procurement->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Confirmed synthetic delivery',
                'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '6']]]);
            $orders[] = $order;
            $deliveries[] = $received->lines()->sole();
        }
        [$first, $second] = $orders;
        $route = '/procurement/orders/'.$first->id.'/match';
        $payload = array_replace($this->matchPayload($day, $deliveries[0]->id, '6', 'Synthetic consolidated invoice'), [
            'additional_order_ids' => [$second->id], 'invoice_total' => '1290.00', 'invoice_tax' => '90.00',
            'lines' => array_map(fn ($line) => ['receipt_line_id' => $line->id, 'quantity' => '6', 'unit_price' => '100.00'], $deliveries),
        ]);
        $this->useAccount($company, $owner);
        $picker = '/procurement/orders/'.$first->id.'/match-invoice';
        $this->get($picker)->assertInertia(fn ($page) => $page->component('Procurement/MatchInvoice')
            ->where('anchor.id', $first->id)->where('choices.0.id', $second->id)->has('groups', 1));
        $this->get($picker.'?additional_order_ids[]='.$second->id)->assertInertia(fn ($page) => $page
            ->where('groups.1.id', $second->id)->where('groups.1.receipts.0.id', $deliveries[1]->id));
        $this->get($picker.'?additional_order_ids[]=99999999')->assertNotFound();
        $duplicate = $payload;
        $duplicate['lines'][1] = $duplicate['lines'][0];
        $this->postJson($route, $duplicate)->assertUnprocessable();
        $this->postJson($route, array_replace($payload, ['additional_order_ids' => []]))->assertUnprocessable();
        $this->assertDatabaseCount('business_documents', 0);
        $this->post($route, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $bill = BusinessDocument::sole();
        $claim = PurchaseBillMatch::sole();
        $this->assertSame(129000, $bill->total_minor);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('purchase_bill_match_orders', 2);
        foreach ($orders as $order) {
            $this->assertDatabaseHas('purchase_bill_match_orders', ['purchase_bill_match_id' => $claim->id,
                'purchase_order_id' => $order->id, 'gross_minor' => 64500, 'tax_minor' => 4500, 'base_gross_minor' => 64500, 'base_tax_minor' => 4500]);
            $this->get('/procurement/orders/'.$order->id)->assertInertia(fn ($page) => $page->where('receiptLines.0.available_units', 0)
                ->where('bills.0.bill.id', $bill->id));
        }
        $this->post($route, $payload)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        try {
            app(DocumentService::class)->updateDraft($bill, ['type' => 'bill', 'currency' => 'NGN', 'exchange_rate' => '1', 'issue_date' => $day,
                'contact_mode' => 'existing', 'contact_id' => $supplier->id, 'reference' => $bill->reference,
                'lines' => [['description' => 'Changed terms', 'quantity' => '1', 'unit_price_minor' => 10000,
                    'tax_code_id' => $tax->id, 'account_id' => $this->account($company, '6000')->id]]], $owner->id);
            $this->fail('A consolidated bill draft changed without rematching its receipts.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('match the corrected supplier invoice', $error->getMessage());
        }
        $this->assertSame(129000, $bill->fresh()->total_minor);
        app(DocumentLifecycleService::class)->cancelUnposted($bill, $owner, 'Synthetic invoice replaced before posting.');
        foreach ($orders as $order) {
            $this->get('/procurement/orders/'.$order->id)->assertInertia(fn ($page) => $page->where('receiptLines.0.available_units', 60000));
        }
        $this->post($route, array_replace($payload, $this->confirmed()))->assertRedirect()->assertSessionHasNoErrors();
        $replacement = BusinessDocument::where('status', 'draft')->sole();
        $this->post('/documents/view/'.$replacement->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $journal = JournalEntry::sole();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $this->account($company, '2000')->id,
            'credit_minor' => 129000, 'debit_minor' => 0]);
        $this->assertSame(80000, app(PurchaseCommitments::class)->position($company, $day, [])['open_order_minor']);
        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $package = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($package)['manifest'];
        $this->assertSame(4, $manifest['counts']['purchase_bill_match_orders']);
        app(FinancialHistoryValidator::class)->check($package, $manifest);
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($package, $manifest)));
        $allocation = $rows->firstWhere('entity', 'purchase_bill_match_orders')['record'];
        $this->assertPurchaseArchiveRejectsChange($package, 'purchase_bill_match_orders', $allocation['ref'],
            ['base_gross_minor' => $allocation['base_gross_minor'] + 1], 'Multi-order bill allocations do not reconcile');
        $line = $rows->where('entity', 'journal_lines')->pluck('record')->first(fn ($item) => isset($item['purchase_bill_match_order_id']));
        $this->assertPurchaseArchiveRejectsChange($package, 'journal_lines', $line['ref'],
            ['purchase_bill_match_order_id' => $allocation['ref']], 'Attributed journal lines do not reconcile');
    }

    public function test_independent_approval_delivery_and_match_precede_the_standard_ap_journal(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        $day = $company->localNow()->toDateString();
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive', 'procurement.match', 'documents.view', 'documents.create']);
        $this->put('/procurement/policy', ['required' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->setLimit($role, '1000.00');
        $request = $this->request($company, $supplier);
        $this->assertSame(107500, $request->base_total_minor);
        $requestUrl = '/procurement/requests/'.$request->id;
        $this->postJson($requestUrl.'/review', ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->postJson($requestUrl.'/order', $this->confirmed())->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->postJson($requestUrl.'/review', ['decision' => 'approve', 'confirmed' => true])
            ->assertUnprocessable()->assertJsonPath('message', 'An independent approver with a sufficient configured approval limit is required.');
        $this->useAccount($company, $owner);
        $this->setLimit($role, '1200.00');
        $this->useAccount($company, $reviewer);
        $this->get($requestUrl)->assertInertia(fn ($page) => $page->where('requisition.base_total_minor', 107500)->where('canReview', true));
        $this->post($requestUrl.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(120000, $request->fresh()->review_limit_minor);
        $this->useAccount($company, $owner);
        $issue = $this->confirmed();
        $this->post($requestUrl.'/order', $issue)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($requestUrl.'/order', $issue)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $order = PurchaseOrder::sole();
        $url = '/procurement/orders/'.$order->id;
        $line = $request->lines()->sole();
        $goods = ['received_on' => $day, 'reference' => 'Synthetic delivery A', 'lines' => [['line_id' => $line->id, 'quantity' => '4']]] + $this->confirmed();
        $this->postJson($url.'/receive', $goods)->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/receive', $goods)->assertRedirect()->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::sole();
        $receiptLine = $receipt->lines()->sole();
        $this->postJson($url.'/receive', ['reference' => 'Synthetic excess delivery', 'lines' => [['line_id' => $line->id, 'quantity' => '7']]]
            + $this->confirmed() + $goods)->assertUnprocessable();
        $match = $this->matchPayload($day, $receiptLine->id, '4', 'Synthetic Supplier Invoice');
        $this->postJson($url.'/match', $match)->assertForbidden();
        $this->useAccount($company, $owner);
        $this->postJson($url.'/match', $this->matchPayload($day, $receiptLine->id, '5', 'Synthetic Overclaim'))->assertUnprocessable();
        $wrongPrice = $this->matchPayload($day, $receiptLine->id, '4', 'Synthetic Incorrect Price');
        $wrongPrice['lines'][0]['unit_price'] = '101.00';
        $this->postJson($url.'/match', $wrongPrice)->assertUnprocessable()
            ->assertJsonPath('message', 'The supplier invoice unit price differs from the approved order price.');
        $wrongVat = array_replace($this->matchPayload($day, $receiptLine->id, '4', 'Synthetic Incorrect VAT'), ['invoice_tax' => '29.99']);
        $this->postJson($url.'/match', $wrongVat)->assertUnprocessable();
        $this->assertDatabaseCount('business_documents', 0);
        $this->post($url.'/match', $match)->assertRedirect()->assertSessionHasNoErrors();
        $bill = BusinessDocument::sole();
        $this->assertSame(['draft', 43000, 3000, $order->number], [$bill->status, $bill->total_minor, $bill->tax_minor, $bill->metadata['procurement_reference']]);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->postJson($url.'/match', $this->matchPayload($day, $receiptLine->id, '1', 'synthetic supplier invoice'))->assertUnprocessable();
        $this->get($url)->assertInertia(fn ($page) => $page->where('receiptLines.0.available_units', 0)->where('bills.0.bill.number', $bill->number));
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $journal = JournalEntry::sole();
        $this->assertSame('posted', $bill->fresh()->status);
        foreach (['2000' => [0, 43000], '6000' => [40000, 0], '1150' => [3000, 0]] as $code => [$debit, $credit]) {
            $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $this->account($company, $code)->id,
                'debit_minor' => $debit, 'credit_minor' => $credit]);
        }
        $this->assertDatabaseHas('audit_events', ['event' => 'procurement.bill_matched', 'auditable_id' => $bill->id, 'company_id' => $company->id]);
        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseCount('purchase_bill_matches', 1);
        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)));
        $this->assertSame($order->number, $rows->firstWhere('entity', 'purchase_orders')['record']['number']);
        $this->assertSame($order->number, $rows->firstWhere('entity', 'business_documents')['record']['metadata']['procurement_reference']);
        $this->assertSame(40000, $rows->firstWhere('entity', 'purchase_bill_match_lines')['record']['quantity_units']);
    }

    public function test_matching_policy_guards_manual_bills_and_changed_claims_release_on_cancellation(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '1500.00');
        $this->put('/procurement/policy', ['required' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $manual = $this->manualBill($company, $supplier, $owner, 'Unmatched invoice');
        $this->postJson('/documents/view/'.$manual->id.'/post')->assertUnprocessable();
        $this->assertSame('draft', $manual->fresh()->status);
        $day = $company->localNow()->toDateString();
        $request = $this->request($company, $supplier);
        $line = $request->lines()->sole();
        $order = $this->issue($company, $owner, $reviewer, $request);
        $url = '/procurement/orders/'.$order->id;
        $this->useAccount($company, $reviewer);
        $this->post($url.'/receive', ['received_on' => $day, 'reference' => 'First receipt', 'lines' => [['line_id' => $line->id, 'quantity' => '1']]]
            + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post($url.'/close', ['reason' => 'Supplier cannot deliver the remaining stock.', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $receiptLine = PurchaseReceipt::sole()->lines()->sole();
        $this->post($url.'/match', $this->matchPayload($day, $receiptLine->id, '1', 'Matched invoice'))->assertRedirect()->assertSessionHasNoErrors();
        $match = PurchaseBillMatch::sole();
        $bill = $match->bill;
        $bill->lines()->sole()->update(['description' => 'Unapproved item']);
        $this->postJson('/documents/view/'.$bill->id.'/post')->assertUnprocessable()
            ->assertJsonPath('message', 'The bill terms differ from the reviewed purchase match. Cancel this draft and match the correct supplier invoice.');
        app(DocumentLifecycleService::class)->cancelUnposted($bill, $owner, 'Reissue the bill from its approved purchase terms.');
        $this->assertNull($match->fresh()->active_invoice_key);
        $this->post($url.'/match', $this->matchPayload($day, $receiptLine->id, '1', 'Matched invoice'))->assertRedirect()->assertSessionHasNoErrors();
        $replacement = PurchaseBillMatch::where('id', '!=', $match->id)->sole()->bill;
        $this->post('/documents/view/'.$replacement->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $bill->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->useAccount($company, $reviewer);
        $this->postJson($url.'/receive', ['received_on' => $day, 'reference' => 'Late unapproved receipt', 'lines' => [['line_id' => $line->id, 'quantity' => '1']]]
            + $this->confirmed())->assertUnprocessable();
        $this->assertDatabaseCount('purchase_receipts', 1);
    }

    public function test_amendment_replaces_only_future_deliveries_and_reserves_the_net_change(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '1200.00');
        $request = $this->request($company, $supplier);
        $original = $this->issue($company, $owner, $reviewer, $request);
        $originalPath = '/procurement/orders/'.$original->id;
        $line = $request->lines()->sole();
        $this->useAccount($company, $reviewer);
        $this->post($originalPath.'/receive', ['received_on' => '2026-11-10', 'reference' => 'Synthetic earlier delivery',
            'lines' => [['line_id' => $line->id, 'quantity' => '4']]] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $oldReceipt = PurchaseReceipt::sole()->lines()->sole();
        $oldRecord = $oldReceipt->toArray();
        $this->travelTo(CarbonImmutable::parse('2026-11-11 12:00', 'Africa/Lagos'));
        $this->useAccount($company, $owner);
        $this->get('/procurement?amend_order='.$original->id)->assertInertia(fn ($page) => $page->where('amendment.order.id', $original->id)
            ->where('amendment.outstanding.0.units', 60000)->where('amendment.outstanding.0.unit_price', '100.00'));
        $data = $this->amendmentPayload($original, $line->account_id, $line->tax_code_id);
        $this->post($originalPath.'/amendments', $data)->assertRedirect()->assertSessionHasNoErrors();
        $amendment = $original->amendments()->sole();
        $path = '/procurement/requests/'.$amendment->id;
        $this->post($originalPath.'/amendments', $data)->assertRedirect($path)->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson($originalPath.'/amendments', $this->confirmed() + $data)->assertUnprocessable();
        $this->postJson($originalPath.'/close', ['reason' => 'Synthetic unauthorized cancellation', 'confirmed' => true])->assertUnprocessable();
        $this->postJson($path.'/review', ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->postJson($path.'/order', $this->confirmed())->assertUnprocessable();
        $this->assertSame($supplier->id, $amendment->supplier_id);
        $this->assertSame(70950, $amendment->base_total_minor);
        $positions = app(PurchaseCommitments::class);
        $this->assertSame(['reserved_minor' => 0, 'open_order_minor' => 100000], $positions->position($company, '2026-11-11', []));
        $this->useAccount($company, $reviewer);
        $this->post($path.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/order', $this->confirmed())->assertForbidden();
        $this->assertNull($original->fresh()->closed_at);
        $this->assertSame(['reserved_minor' => 6000, 'open_order_minor' => 100000], $positions->position($company, '2026-11-11', []));
        $this->assertSame(['reserved_minor' => 0, 'open_order_minor' => 100000], $positions->position($company, '2026-11-10', []));
        $this->useAccount($company, $owner);
        $this->post($path.'/order', $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $replacement = $amendment->order()->sole();
        $this->assertNotSame($original->number, $replacement->number);
        $this->assertSame(['reserved_minor' => 0, 'open_order_minor' => 106000], $positions->position($company, '2026-11-11', []));
        $this->assertSame(['reserved_minor' => 0, 'open_order_minor' => 100000], $positions->position($company, '2026-11-10', []));
        $this->assertSame(10000, $line->fresh()->unit_price_minor);
        $this->assertSame($oldRecord, $oldReceipt->fresh()->toArray());
        $this->get($originalPath)->assertInertia(fn ($page) => $page->where('canReceive', false)
            ->where('amendments.data.0.order.id', $replacement->id)->where('amendments.data.0.amendment_reference', 'SYN-VENDOR-REVISED'));
        $this->get('/procurement/orders/'.$replacement->id)->assertInertia(fn ($page) => $page->where('replacedOrder.id', $original->id));
        $this->useAccount($company, $reviewer);
        $this->postJson($originalPath.'/receive', ['received_on' => '2026-11-11', 'reference' => 'Synthetic late delivery',
            'lines' => [['line_id' => $line->id, 'quantity' => '1']]] + $this->confirmed())->assertUnprocessable();
        $newUrl = '/procurement/orders/'.$replacement->id;
        $this->post($newUrl.'/receive', ['received_on' => '2026-11-11', 'reference' => 'Synthetic revised delivery',
            'lines' => [['line_id' => $amendment->lines()->sole()->id, 'quantity' => '2']]] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post($originalPath.'/match', $this->matchPayload('2026-11-11', $oldReceipt->id, '4', 'Original order bill'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $newReceipt = PurchaseReceipt::where('purchase_order_id', $replacement->id)->sole()->lines()->sole();
        $this->postJson($newUrl.'/match', $this->matchPayload('2026-11-11', $newReceipt->id, '2', 'Wrong replacement price'))->assertUnprocessable();
        $latestBill = ['invoice_total' => '236.50', 'invoice_tax' => '16.50', 'lines' => [
            ['receipt_line_id' => $newReceipt->id, 'quantity' => '2', 'unit_price' => '110.00'],
        ]] + $this->matchPayload('2026-11-11', $newReceipt->id, '2', 'Revised order bill');
        $this->post($newUrl.'/match', $latestBill)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([43000, 23650], BusinessDocument::orderBy('id')->pluck('total_minor')->all());
        $this->assertDatabaseCount('journal_entries', 0);
        foreach (BusinessDocument::orderBy('id')->get() as $bill) {
            $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(['reserved_minor' => 0, 'open_order_minor' => 44000], $positions->position($company, '2026-11-11', []));
        $otherSupplier = Contact::create(['company_id' => $company->id, 'type' => 'supplier', 'name' => 'Synthetic unrelated supplier']);
        Storage::fake('local');
        $zip = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($zip)['manifest'];
        $archive = collect(iterator_to_array($inspector->rows($zip, $manifest)))->pluck('record')->keyBy('ref');
        $archived = $archive->get('purchase_requests:'.$amendment->id);
        $this->assertSame('purchase_orders:'.$original->id, $archived['replaces_order_id']);
        $this->assertSame('SYN-VENDOR-REVISED', $archived['amendment_reference']);
        $this->assertArrayNotHasKey('amendment_basis', $archived);
        $this->assertArrayNotHasKey('claimed_order_id', $archived);
        $this->assertPurchaseArchiveRejectsChange($zip, 'purchase_requests', $archived['ref'],
            ['supplier_id' => 'contacts:'.$otherSupplier->id], 'original supplier and accounting scope');
        $this->assertDatabaseCount('journal_entries', 2);
        $this->companyFixture();
        $this->get('/procurement?amend_order='.$original->id)->assertNotFound();
        $this->postJson($originalPath.'/amendments', $data)->assertNotFound();
    }

    public function test_an_approved_amendment_becomes_stale_if_more_stock_arrives_before_issue(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '1200.00');
        $request = $this->request($company, $this->supplier($company));
        $order = $this->issue($company, $owner, $reviewer, $request);
        $line = $request->lines()->sole();
        $path = '/procurement/orders/'.$order->id;
        $data = $this->amendmentPayload($order, $line->account_id, $line->tax_code_id);
        $this->post($path.'/amendments', $data)->assertRedirect()->assertSessionHasNoErrors();
        $amendment = $order->amendments()->sole();
        $requestPath = '/procurement/requests/'.$amendment->id;
        $this->useAccount($company, $reviewer);
        $this->post($requestPath.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path.'/receive', ['received_on' => $company->localNow()->toDateString(), 'reference' => 'New delivery during approval',
            'lines' => [['line_id' => $line->id, 'quantity' => '1']]] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->postJson($requestPath.'/order', $this->confirmed())->assertUnprocessable();
        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertNull($order->fresh()->closed_at);
        $this->post($requestPath.'/withdraw', ['reason' => 'Recalculate the outstanding deliveries.', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($amendment->fresh()->claimed_order_id);
        $this->assertSame($order->id, $amendment->fresh()->replaces_order_id);
        $this->postJson($path.'/amendments', $this->confirmed() + $data)->assertUnprocessable();
        $this->post($path.'/amendments', $this->amendmentPayload($order, $line->account_id, $line->tax_code_id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('purchase_requests', 3);
    }

    public function test_foreign_tenant_cannot_read_and_legacy_bills_keep_their_ordinary_posting_path_before_activation(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        $request = $this->request($company, $supplier);
        [$other, $otherOwner] = $this->companyFixture();
        $this->get('/procurement/requests/'.$request->id)->assertNotFound();
        $this->postJson('/procurement/requests/'.$request->id.'/order', $this->confirmed())->assertNotFound();
        $this->assertNotSame($company->id, $other->id);
        $this->useAccount($company, $owner);
        $bill = $this->manualBill($company, $supplier, $owner, 'Legacy synthetic invoice');
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $bill->fresh()->status);
        $this->assertDatabaseCount('purchase_bill_matches', 0);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertNotSame($owner->id, $otherOwner->id);
    }

    public function test_a_supplier_invoice_reference_already_posted_as_an_ordinary_bill_cannot_be_matched(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        $legacy = $this->manualBill($company, $supplier, $owner, 'Vendor invoice 105');
        $this->post('/documents/view/'.$legacy->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '1200.00');
        $request = $this->request($company, $supplier);
        $order = $this->issue($company, $owner, $reviewer, $request);
        $path = '/procurement/orders/'.$order->id;
        $day = $company->localNow()->toDateString();
        $this->useAccount($company, $reviewer);
        $this->post($path.'/receive', ['received_on' => $day, 'reference' => 'Synthetic delivery',
            'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '1']]] + $this->confirmed())
            ->assertRedirect()->assertSessionHasNoErrors();
        $receiptLine = $order->receipts()->sole()->lines()->sole();
        $this->useAccount($company, $owner);
        $this->postJson($path.'/match', $this->matchPayload($day, $receiptLine->id, '1', 'vendor invoice 105'))
            ->assertUnprocessable()->assertJsonPath('message', 'This supplier invoice reference is already used by an existing bill.');
        $this->assertDatabaseCount('purchase_bill_matches', 0);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_foreign_invoice_cannot_exceed_the_approved_functional_limit_at_its_accounting_rate(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $this->setLimit($role, '1650000.00');
        $request = $this->request($company, $this->supplier($company), 'USD', '1500');
        $this->assertSame(161250000, $request->base_total_minor);
        $order = $this->issue($company, $owner, $reviewer, $request);
        $path = '/procurement/orders/'.$order->id;
        $day = $company->localNow()->toDateString();
        $this->useAccount($company, $reviewer);
        $this->post($path.'/receive', ['received_on' => $day, 'reference' => 'Synthetic foreign delivery',
            'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '10']]] + $this->confirmed())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $input = $this->matchPayload($day, PurchaseReceipt::sole()->lines()->sole()->id, '10', 'Synthetic foreign invoice');
        $this->postJson($path.'/match', array_replace($input, ['exchange_rate' => '1600']))
            ->assertUnprocessable()->assertJsonPath('message', 'The matched invoices at their accounting rates exceed the approver’s functional-currency limit.');
        $this->assertDatabaseCount('business_documents', 0);
        $this->post($path.'/match', array_replace($input, ['exchange_rate' => '1520']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(163400000, PurchaseBillMatch::sole()->base_gross_minor);
        $this->assertSame('USD', BusinessDocument::sole()->currency);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_receipt_correction_is_independent_and_preserves_active_bill_claims_and_historical_commitments(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        [$receiver, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        $day = $company->localNow()->toDateString();
        $this->setLimit($role, '1200.00');
        $request = $this->request($company, $this->supplier($company));
        $order = $this->issue($company, $owner, $receiver, $request);
        $url = '/procurement/orders/'.$order->id;
        $this->useAccount($company, $receiver);
        $this->post($url.'/receive', ['received_on' => $day, 'reference' => 'Courier delivery D58',
            'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '8']]] + $this->confirmed())
            ->assertRedirect()->assertSessionHasNoErrors();
        $line = PurchaseReceipt::sole()->lines()->sole();
        $this->useAccount($company, $owner);
        $this->post($url.'/match', $this->matchPayload($day, $line->id, '5', 'INV-58'))->assertRedirect()->assertSessionHasNoErrors();
        $existing = BusinessDocument::sole();
        $this->post($url.'/close', ['reason' => 'Close the balance of the original purchase terms.', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $commitments = app(PurchaseCommitments::class);
        $this->assertSame(80000, $commitments->position($company, $day, ['id' => $request->id])['open_order_minor']);

        $this->travel(2)->days();
        $path = $url.'/receipt-corrections';
        $payload = ['line_id' => $line->id, 'quantity' => '3', 'reference' => 'GRN correction C58',
            'reason' => 'Carrier reported three units short.'] + $this->confirmed();
        $this->postJson($path, $payload)->assertForbidden();
        $this->useAccount($company, $receiver);
        $this->postJson($path, array_replace($payload, ['quantity' => '4']))->assertUnprocessable();
        $this->from($url)->post($path, $payload)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->post($path, $payload)->assertRedirect($url)->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson($path, array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $correction = PurchaseReceiptCorrection::sole();
        $review = $path.'/'.$correction->id.'/review';
        $approved = ['decision' => 'approve', 'confirmed' => true];
        $this->get($url)->assertInertia(fn ($page) => $page->where('receiptLines.0.confirmed_units', 80000)->where('receiptCorrections.0.canReview', false));
        $this->postJson($review, $approved)->assertForbidden();
        $this->useAccount($company, $owner);
        $this->get($url)->assertInertia(fn ($page) => $page->where('receiptCorrections.0.canReview', true));
        $this->post($url.'/match', $this->matchPayload($day, $line->id, '1', 'INV-58-B'))->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($review, $approved)->assertUnprocessable();
        $this->assertSame('pending', $correction->fresh()->status);
        $other = BusinessDocument::where('reference', 'INV-58-B')->sole();
        app(DocumentLifecycleService::class)->cancelUnposted($other, $owner, 'Supplier withdrew this additional invoice.');
        $this->post($review, $approved)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($review, $approved)->assertUnprocessable();
        $this->assertSame(80000, $line->fresh()->quantity_units);
        $this->assertSame(50000, $line->fresh()->confirmedUnits());
        $this->get($url)->assertInertia(fn ($page) => $page->where('receiptLines.0.available_units', 0)->where('receiptCorrections.0.status', 'approved'));
        $this->postJson($url.'/match', $this->matchPayload($day, $line->id, '1', 'INV-58-C'))->assertUnprocessable();
        $this->assertSame(53750, $existing->fresh()->total_minor);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertSame(80000, $commitments->position($company, $day, ['id' => $request->id])['open_order_minor']);
        $this->assertSame(50000, $commitments->position($company, $company->localNow()->toDateString(), ['id' => $request->id], lock: true)['open_order_minor']);
        $this->assertDatabaseHas('audit_events', ['event' => 'procurement.receipt_correction_approved', 'auditable_id' => $correction->id,
            'company_id' => $company->id, 'user_id' => $owner->id]);

        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $zip = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($zip)['manifest'];
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($zip, $manifest)));
        $receipt = $rows->firstWhere('entity', 'purchase_receipt_lines')['record'];
        $this->assertSame(30000, $receipt['corrected_units']);
        $this->assertSame($receipt['ref'], $rows->firstWhere('entity', 'purchase_receipt_corrections')['record']['purchase_receipt_line_id']);
    }

    public function test_limited_procurement_user_signs_in_to_an_authorized_module(): void
    {
        [$company, $owner] = $this->companyFixture();
        $password = Str::random(40);
        [$reviewer] = $this->member($company, $owner, ['procurement.view', 'procurement.approve'], $password);
        auth()->logout();
        $this->flushSession();
        $this->post('/login', ['login' => $reviewer->username, 'password' => $password])->assertRedirect('/procurement');
        $this->get('/')->assertRedirect('/procurement');
        $this->get('/procurement')->assertOk();
        $this->get('/dashboard')->assertForbidden();
    }

    private function issue(Company $company, User $owner, User $reviewer, PurchaseRequest $request): PurchaseOrder
    {
        $url = '/procurement/requests/'.$request->id;
        $this->useAccount($company, $reviewer);
        $this->post($url.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post($url.'/order', $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();

        return PurchaseOrder::sole();
    }

    private function request(Company $company, Contact $supplier, string $currency = 'NGN', string $rate = '1'): PurchaseRequest
    {
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $this->post('/procurement/requests', ['supplier_id' => $supplier->id, 'purpose' => 'Synthetic approved procurement',
            'currency' => $currency, 'exchange_rate' => $rate,
            'lines' => [['description' => 'Synthetic order item', 'quantity' => '10', 'unit_price' => '100.00',
                'tax_code_id' => $tax->id, 'account_id' => $this->account($company, '6000')->id]]] + $this->confirmed())
            ->assertRedirect()->assertSessionHasNoErrors();

        return PurchaseRequest::where('company_id', $company->id)->sole();
    }

    private function matchPayload(string $date, int $lineId, string $qty, string $reference): array
    {
        return ['supplier_invoice_date' => $date, 'posting_date' => $date, 'exchange_rate' => '1', 'invoice_reference' => $reference,
            'invoice_total' => Money::toDecimal(Money::multiply(10750, $qty)), 'invoice_tax' => Money::toDecimal(Money::multiply(750, $qty)),
            'lines' => [['receipt_line_id' => $lineId, 'quantity' => $qty, 'unit_price' => '100.00']]] + $this->confirmed();
    }

    private function manualBill(Company $company, Contact $supplier, User $owner, string $reference): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, [
            'type' => 'bill', 'contact_mode' => 'existing', 'contact_id' => $supplier->id, 'currency' => 'NGN',
            'exchange_rate' => '1', 'issue_date' => $company->localNow()->toDateString(), 'reference' => $reference,
            'lines' => [['description' => 'Synthetic vendor charge', 'unit_price_minor' => 5000, 'quantity' => '1']],
        ], $owner->id);
    }

    private function account(Company $company, string $code): Account
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole();
    }

    private function supplier(Company $company): Contact
    {
        return Contact::create(['company_id' => $company->id, 'type' => 'supplier', 'name' => 'Synthetic approved supplier']);
    }

    private function setLimit(Role $role, string $limit): void
    {
        $this->put('/procurement/limits/'.$role->id, ['limit' => $limit, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function confirmed(): array
    {
        return ['confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function amendmentPayload(PurchaseOrder $order, int $account, int $tax): array
    {
        $basis = app(ProcurementService::class)->amendmentBasis($order->fresh());

        return ['amendment_basis' => $basis['sha256'], 'purpose' => 'Synthetic revised undelivered items', 'amendment_reference' => 'SYN-VENDOR-REVISED',
            'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['account_id' => $account, 'tax_code_id' => $tax,
                'description' => 'Synthetic revised order item', 'quantity' => '6', 'unit_price' => '110.00']]] + $this->confirmed();
    }

    private function assertPurchaseArchiveRejectsChange(string $source, string $entity, string $ref, array $changes, string $message): void
    {
        $path = dirname($source).'/synthetic-purchasing-tampered.zip';
        $this->assertTrue(copy($source, $path));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $entry = 'records/'.$entity.'.jsonl';
        $records = explode("\n", trim($zip->getFromName($entry)));
        foreach ($records as &$record) {
            $row = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
            if ($row['ref'] === $ref) {
                $record = json_encode(array_replace($row, $changes), JSON_THROW_ON_ERROR);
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
        $verified = app(PackageInspector::class)->inspect($path)['manifest'];
        try {
            app(FinancialHistoryValidator::class)->check($path, $verified);
            $this->fail('Changed purchasing records passed financial reconciliation.');
        } catch (DomainException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }

    private function member(Company $company, User $owner, array $permissions, ?string $password = null): array
    {
        $service = app(RoleManagementService::class);
        $role = $service->save($company, $owner, ['name' => 'Synthetic procurement reviewer', 'slug' => 'proc_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true]);
        $actor = User::create(['name' => 'Synthetic procurement user', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => $password ?? Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $service->assign($company, $owner, $actor, [$role->id]);

        return [$actor, $role];
    }

    private function useAccount(Company $c, User $u): void
    {
        $this->actingAs($u)->withSession(['company_id' => $c->id, 'password_hash_web' => $u->getAuthPassword()]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ProcurementQuote;
use App\Models\ProcurementRfq;
use App\Models\PurchaseRequest;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class ProcurementRfqWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_same_scope_quotes_keep_exact_pricing_and_require_separate_requisition_approval(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        $rfq = $this->open($company);
        $url = '/procurement/rfqs/'.$rfq->id;
        $vetted = $this->supplier($company, 'Vetted supplier');
        $tax = TaxCode::where('company_id', $company->id)->where('rate', '0.075000')->firstOrFail();
        $selectedInput = $this->quote($rfq, $company, $vetted, 'VF-30', $tax->id);
        $selectedInput['lines'][0]['quantity'] = '1000';
        $this->from($url)->post($url.'/quotes', $selectedInput)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->post($url.'/quotes', $selectedInput)->assertHeader('X-Idempotent-Replay', 'true');
        $selected = ProcurementQuote::sole();
        $foreign = $this->quote($rfq, $company, $this->supplier($company, 'External supplier'), 'EXT-15');
        $foreign['currency'] = 'USD';
        $foreign['exchange_rate'] = '1500';
        $foreign['lines'][0]['unit_price'] = '0.08';
        $foreign['lines'][1]['unit_price'] = '0.04';
        $this->post($url.'/quotes', $foreign)->assertRedirect($url)->assertSessionHasNoErrors();

        $this->get($url.'/scope')->assertOk()->assertSee('Rack installation')->assertDontSee('Internal procurement purpose')
            ->assertDontSee('VF-30')->assertDontSee('Vetted supplier');
        $this->get($url)->assertInertia(fn ($page) => $page->component('Procurement/RfqShow')
            ->where('lines.0.quantity', '2.5000')->where('quotes.0.base_total_minor', 36000)
            ->where('quotes.1.base_total_minor', 31000)->where('quotes.1.canSelect', false));
        $decision = ['quote_id' => $selected->id, 'reason' => 'Meets the scope with lower delivered cost.', 'confirmed' => true];
        $this->postJson($url.'/selection', $decision)->assertForbidden();
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->useAccount($company, $reviewer);
        $this->postJson($url.'/selection', array_replace($decision, ['confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->from($url)->post($url.'/selection', $decision)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->get($url)->assertInertia(fn ($page) => $page->where('rfq.selection_reason', $decision['reason'])->where('canSubmit', false));
        $this->postJson($url.'/requisition', $this->confirmed())->assertForbidden();
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('journal_entries', 0);

        $this->useAccount($company, $owner);
        $confirm = $this->confirmed();
        $this->post($url.'/requisition', $confirm)->assertRedirect()->assertSessionHasNoErrors();
        $pr = PurchaseRequest::sole();
        $prUrl = '/procurement/requests/'.$pr->id;
        $this->post($url.'/requisition', $confirm)->assertRedirect($prUrl)->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson($url.'/requisition', $this->confirmed())->assertUnprocessable();
        $this->assertSame([$selected->id, 'submitted', $vetted->id, 31000, $owner->id],
            [$pr->procurement_quote_id, $pr->status, $pr->supplier_id, $pr->total_minor, $pr->requested_by]);
        $this->assertSame('requisition', $rfq->fresh()->status);
        $this->assertDatabaseHas('purchase_request_lines', ['purchase_request_id' => $pr->id, 'quantity_units' => 25000,
            'description' => 'Rack installation', 'unit_price_minor' => 10000, 'tax_code_id' => $tax->id]);
        $this->get($prUrl)->assertInertia(fn ($page) => $page->where('quoteSource.reference', 'VF-30'));
        $this->postJson($prUrl.'/review', ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->postJson($prUrl.'/order', $this->confirmed())->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->postJson($prUrl.'/review', ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->useAccount($company, $owner);
        $this->put('/procurement/limits/'.$role->id, ['limit' => '310.00', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $reviewer);
        $this->post($prUrl.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post($prUrl.'/order', $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('purchase_orders', 1);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('business_documents', 0);
    }

    public function test_foreign_scope_incomplete_pricing_and_superseded_or_expired_offers_are_unusable(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$outside] = $this->companyFixture();
        [$reviewer] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        $this->useAccount($company, $owner);
        $rfq = $this->open($company);
        $different = $this->open($company);
        $url = '/procurement/rfqs/'.$rfq->id;
        $vendor = $this->supplier($company, 'Local vendor');
        $payload = $this->quote($rfq, $company, $vendor, 'DOC-1');
        $this->postJson($url.'/quotes', array_replace($payload, ['lines' => [$payload['lines'][0]]]))->assertUnprocessable();
        $this->postJson($url.'/quotes', array_replace($payload, ['lines' => [$payload['lines'][0], $payload['lines'][0]]]))->assertUnprocessable();
        $incorrect = $payload;
        $incorrect['lines'][0]['line_id'] = $different->lines()->first()->id;
        $this->postJson($url.'/quotes', $incorrect)->assertUnprocessable();
        $this->postJson($url.'/quotes', array_replace($payload, ['supplier_id' => $this->supplier($outside, 'Other company')->id]))->assertNotFound();
        $this->postJson($url.'/quotes', array_replace($payload, ['delivery_on' => $company->localNow()->subDay()->toDateString()]))->assertUnprocessable();
        $this->assertDatabaseCount('procurement_quotes', 0);
        $this->post($url.'/quotes', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $first = ProcurementQuote::sole();
        $expired = $this->quote($rfq, $company, $vendor, 'EXPIRED');
        $expired['quoted_on'] = $expired['valid_until'] = $company->localNow()->subDay()->toDateString();
        $this->post($url.'/quotes', $expired)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/quotes', $this->quote($rfq, $company, $vendor, 'doc-1'))->assertRedirect()->assertSessionHasNoErrors();
        $latest = ProcurementQuote::latest('id')->firstOrFail();
        $this->useAccount($company, $reviewer);
        $reason = ['reason' => 'Fit for the specified scope.', 'confirmed' => true];
        $this->postJson($url.'/selection', ['quote_id' => $first->id] + $reason)->assertUnprocessable()->assertJsonPath('message', 'A newer entry exists for this supplier quote reference.');
        $this->postJson($url.'/selection', ['quote_id' => ProcurementQuote::where('reference', 'EXPIRED')->sole()->id] + $reason)
            ->assertUnprocessable()->assertJsonPath('message', 'The supplier quote has expired.');
        $this->post('/procurement/rfqs/'.$different->id.'/selection', ['quote_id' => $latest->id] + $reason)->assertNotFound();
        $this->post($url.'/selection', ['quote_id' => $latest->id] + $reason)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/reopen', ['reason' => 'Supplier updated delivery terms.', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($rfq->fresh()->selected_quote_id);
        $this->assertDatabaseHas('audit_events', ['event' => 'procurement.rfq_reopened', 'auditable_id' => $rfq->id]);
        [, $outsider] = $this->companyFixture();
        $this->get($url)->assertNotFound();
        $this->assertNotSame($reviewer->id, $outsider->id);
    }

    public function test_quote_evidence_is_private_and_export_links_preserve_the_original_source(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        [$reviewer] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        [$receiver] = $this->member($company, $owner, ['procurement.view', 'procurement.receive']);
        $rfq = $this->open($company);
        $url = '/procurement/rfqs/'.$rfq->id;
        $this->post($url.'/quotes', $this->quote($rfq, $company, $this->supplier($company, 'Evidence vendor'), 'EVID-2'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $quote = ProcurementQuote::sole();
        $attachments = '/attachments/procurement-quotes/'.$quote->id;
        $file = fn () => UploadedFile::fake()->createWithContent('quotation.pdf', "%PDF-1.4\nFixture");
        $result = $this->postJson($attachments, ['file' => $file()])->assertCreated();
        $download = $result->json('attachment.download_url');
        $this->useAccount($company, $receiver);
        $this->get($url)->assertForbidden();
        $this->get($download)->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->get($url)->assertInertia(fn ($page) => $page->where('quotes.0.attachments.0.download_url', $download)
            ->missing('quotes.0.attachments.0.path')->where('quotes.0.canAttach', false));
        $this->get($download)->assertOk()->assertDownload('quotation.pdf');
        $this->postJson($attachments, ['file' => $file()])->assertForbidden();
        $this->post($url.'/selection', ['quote_id' => $quote->id, 'reason' => 'Verified the attached source quote.', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->postJson($attachments, ['file' => $file()])->assertForbidden();
        $this->post($url.'/requisition', $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();

        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)));
        $offer = $rows->firstWhere('entity', 'procurement_quotes')['record'];
        $this->assertSame($offer['ref'], $rows->firstWhere('entity', 'procurement_rfqs')['record']['selected_quote_id']);
        $this->assertSame($offer['ref'], $rows->firstWhere('entity', 'purchase_requests')['record']['procurement_quote_id']);
        $this->assertSame($offer['ref'], $rows->firstWhere('entity', 'attachments')['record']['attachable_id']);
        $this->assertSame($result->json('attachment.sha256'), $rows->firstWhere('entity', 'attachments')['record']['sha256']);
    }

    public function test_expired_selection_cannot_create_a_requisition_or_issue_a_purchase_order(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        $this->put('/procurement/limits/'.$role->id, ['limit' => '500.00', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $rfq = $this->open($company);
        $url = '/procurement/rfqs/'.$rfq->id;
        $vendor = $this->supplier($company, 'Timed vendor');
        $reason = ['reason' => 'Verified delivery and scope.', 'confirmed' => true];
        $first = $this->quote($rfq, $company, $vendor, 'TIMED');
        $first['valid_until'] = $company->localNow()->toDateString();
        $this->post($url.'/quotes', $first)->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/selection', ['quote_id' => ProcurementQuote::sole()->id] + $reason)->assertRedirect()->assertSessionHasNoErrors();

        $this->travel(2)->days();
        $this->useAccount($company, $owner);
        $this->postJson($url.'/requisition', $this->confirmed())->assertUnprocessable()->assertJsonPath('message', 'The supplier quote has expired. Reopen the RFQ and record updated terms.');
        $this->get($url)->assertInertia(fn ($page) => $page->where('canSubmit', false)->where('quotes.0.expired', true));
        $this->assertDatabaseCount('purchase_requests', 0);
        $this->useAccount($company, $reviewer);
        $this->post($url.'/reopen', $reason)->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $updated = $this->quote($rfq, $company, $vendor, 'TIMED');
        $updated['valid_until'] = $company->localNow()->toDateString();
        $this->post($url.'/quotes', $updated)->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/selection', ['quote_id' => ProcurementQuote::latest('id')->firstOrFail()->id] + $reason)->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post($url.'/requisition', $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $pr = '/procurement/requests/'.PurchaseRequest::sole()->id;
        $this->useAccount($company, $reviewer);
        $this->post($pr.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();

        $this->travel(2)->days();
        $this->useAccount($company, $owner);
        $this->get($pr)->assertInertia(fn ($page) => $page->where('quoteExpired', true)->where('canIssue', false)->where('canWithdraw', true));
        $this->postJson($pr.'/order', $this->confirmed())->assertUnprocessable();
        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    private function open(Company $company): ProcurementRfq
    {
        $account = Account::where('company_id', $company->id)->where('code', '6000')->sole();
        $this->post('/procurement/rfqs', ['purpose' => 'Internal procurement purpose', 'lines' => [
            ['description' => 'Rack installation', 'account_id' => $account->id, 'quantity' => '2.5'],
            ['description' => 'Delivery', 'account_id' => $account->id, 'quantity' => '1'],
        ]] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();

        return ProcurementRfq::latest('id')->firstOrFail();
    }

    private function quote(ProcurementRfq $rfq, Company $company, Contact $supplier, string $reference, ?int $taxCode = null): array
    {
        $lines = $rfq->lines()->pluck('id')->all();

        return ['supplier_id' => $supplier->id, 'reference' => $reference, 'quoted_on' => $company->localNow()->toDateString(),
            'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [
                ['line_id' => $lines[0], 'unit_price' => '100.00', 'tax_code_id' => $taxCode],
                ['line_id' => $lines[1], 'unit_price' => $taxCode ? '41.25' : '50.00'],
            ],
        ] + $this->confirmed();
    }

    private function supplier(Company $company, string $name): Contact
    {
        return Contact::create(['company_id' => $company->id, 'type' => 'supplier', 'name' => $name]);
    }

    private function confirmed(): array
    {
        return ['confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function member(Company $company, User $owner, array $permissions): array
    {
        $service = app(RoleManagementService::class);
        $role = $service->save($company, $owner, ['name' => 'RFQ '.Str::random(8), 'slug' => 'rfq_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true]);
        $actor = User::create(['name' => 'Synthetic RFQ user', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $service->assign($company, $owner, $actor, [$role->id]);

        return [$actor, $role];
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}

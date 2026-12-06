<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentDailyWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 22)->startOfDay());
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic Signer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Local123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Daily Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        Storage::fake('local');
        $signaturePath = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $signatureImage = UploadedFile::fake()->image('signature.png', 100, 40);
        Storage::disk('local')->put($signaturePath, file_get_contents($signatureImage->getRealPath()));
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic Representative', 'active' => true, 'authorized_user_id' => $user->id, 'signature_path' => $signaturePath]);

        return [$user, $company, $signatory];
    }

    private function document(Company $company, User $user, string $type = 'quote', array $data = []): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, $data + ['type' => $type, 'issue_date' => '2026-10-22', 'due_date' => '2026-11-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'reference' => 'INTERNAL-PO-SECRET', 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Customer'],
            'lines' => [['description' => 'Synthetic Service', 'quantity' => '1', 'unit_price_minor' => 10001, 'discount_rate' => '0']]], $user->id);
    }

    public function test_reference_can_be_hidden_without_discarding_internal_business_data(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company, $user, 'quote', ['presentation' => ['reference_visible' => false]]);
        self::assertSame('INTERNAL-PO-SECRET', $document->reference);
        self::assertFalse($document->presentation['layout']['reference_visible']);
        self::assertStringNotContainsString('INTERNAL-PO-SECRET', app(DocumentPresentationService::class)->html($document));
        app(DocumentService::class)->post($document, $user->id);
        self::assertStringNotContainsString('INTERNAL-PO-SECRET', app(DocumentPresentationService::class)->html($document->fresh()));
    }

    public function test_signing_requires_preview_without_approving_or_posting_and_audits_exact_actor(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        $document = $this->document($company, $user);
        $review = $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertOk()->json();
        self::assertStringContainsString($signatory->name, $review['html']);
        $this->post('/documents/view/'.$document->id.'/sign', ['signatory_id' => $signatory->id, 'expected_signature_hash' => $review['hash'], 'facsimile_acknowledged' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $document->refresh();
        self::assertSame('draft', $document->status);
        self::assertSame($user->id, $document->signature_confirmation['user_id']);
        self::assertSame('authorized_signature', $document->signature_confirmation['kind']);
        self::assertSame($signatory->name, $document->presentation_snapshot['signatories'][0]['name']);
        self::assertSame(0, JournalEntry::count());
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'user_id' => $user->id, 'event' => 'document.signature_confirmed']);
        $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertUnprocessable();
    }

    public function test_signature_authority_is_explicit_tenant_scoped_and_cannot_bypass_sign_permission(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        $document = $this->document($company, $user);
        $signatory->update(['authorized_user_id' => null]);
        $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertForbidden();
        $other = Company::create(['name' => 'Other Synthetic', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        $foreign = Signatory::create(['company_id' => $other->id, 'name' => 'Foreign', 'active' => true, 'authorized_user_id' => $user->id]);
        $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $foreign->id])->assertNotFound();
        $user->roles()->wherePivot('company_id', $company->id)->first()->permissions()->detach(Permission::where('slug', 'documents.sign')->value('id'));
        $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertForbidden();
        self::assertSame('draft', $document->fresh()->status);
    }

    public function test_signature_review_rejects_stale_drafts_and_missing_acknowledgement(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        $document = $this->document($company, $user, 'invoice');
        $review = $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertOk()->json();
        $payload = ['signatory_id' => $signatory->id, 'expected_signature_hash' => $review['hash']];
        $this->postJson('/documents/view/'.$document->id.'/sign', $payload)->assertUnprocessable()->assertJsonValidationErrors('facsimile_acknowledged');
        $document->update(['reference' => 'Changed since review']);
        $this->postJson('/documents/view/'.$document->id.'/sign', $payload + ['facsimile_acknowledged' => true])->assertUnprocessable();
        self::assertSame(0, JournalEntry::count());
        self::assertNull($document->fresh()->signature_confirmation);
    }

    private function paymentPayload(Company $company, int $balance = 10001): array
    {
        return ['mode' => 'full', 'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'), 'payment_date' => '2026-10-22', 'exchange_rate' => '1',
            'reference' => 'Synthetic bank transfer', 'notes' => 'Synthetic internal payment note', 'expected_balance_minor' => $balance, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_full_receipt_is_idempotent_and_creates_balanced_journal_allocation_not_status_toggle(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company, $user, 'invoice');
        app(DocumentService::class)->post($document, $user->id);
        $payload = $this->paymentPayload($company);
        $url = '/documents/view/'.$document->id.'/record-payment';
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        self::assertSame(1, Payment::count());
        self::assertSame(2, JournalEntry::count());
        self::assertSame(0, $document->fresh()->balance_minor);
        self::assertSame('paid', $document->fresh()->status);
        self::assertSame(10001, (int) DB::table('payment_allocations')->sum('document_amount_minor'));
        self::assertSame('Synthetic internal payment note', Payment::first()->notes);
        foreach (JournalEntry::with('lines')->get() as $journal) {
            self::assertSame((int) $journal->lines->sum('debit_minor'), (int) $journal->lines->sum('credit_minor'));
        }
    }

    public function test_partial_then_full_receipt_uses_remaining_balance_and_rejects_stale_retries(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company, $user, 'invoice');
        app(DocumentService::class)->post($document, $user->id);
        $payload = array_replace($this->paymentPayload($company), ['mode' => 'partial', 'amount' => '30.00']);
        $url = '/documents/view/'.$document->id.'/record-payment';
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(7001, $document->fresh()->balance_minor);
        self::assertSame('posted', $document->fresh()->status);
        $this->postJson($url, $this->paymentPayload($company))->assertUnprocessable();
        self::assertSame(1, Payment::count());
        $this->post($url, $this->paymentPayload($company, 7001))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(10001, (int) Payment::sum('amount_minor'));
    }

    public function test_payment_shortcut_rejects_prospective_docs_foreign_tenants_and_overallocation(): void
    {
        [$user, $company] = $this->fixture();
        $quote = $this->document($company, $user);
        $this->postJson('/documents/view/'.$quote->id.'/record-payment', $this->paymentPayload($company))->assertUnprocessable();
        $document = $this->document($company, $user, 'invoice');
        app(DocumentService::class)->post($document, $user->id);
        $payload = array_replace($this->paymentPayload($company), ['mode' => 'partial', 'amount' => '1000.00']);
        $this->postJson('/documents/view/'.$document->id.'/record-payment', $payload)->assertUnprocessable();
        self::assertSame(0, Payment::count());
        $user->roles()->wherePivot('company_id', $company->id)->first()->permissions()->detach(Permission::where('slug', 'payments.post')->value('id'));
        $this->postJson('/documents/view/'.$document->id.'/record-payment', $this->paymentPayload($company))->assertForbidden();
        self::assertSame(10001, $document->fresh()->balance_minor);
    }
}

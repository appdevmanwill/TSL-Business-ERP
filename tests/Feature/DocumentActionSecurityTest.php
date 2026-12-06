<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Independent failure-path checks around signature confirmation and invoice receipts. */
class DocumentActionSecurityTest extends TestCase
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
        $user = User::create(['name' => 'Synthetic Security Signer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => 'synthetic-local-only', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Security Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        Storage::fake('local');
        $signaturePath = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $signatureImage = UploadedFile::fake()->image('signature.png', 100, 40);
        Storage::disk('local')->put($signaturePath, file_get_contents($signatureImage->getRealPath()));
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic Delegate', 'active' => true, 'authorized_user_id' => $user->id, 'signature_path' => $signaturePath]);

        return [$user, $company, $signatory];
    }

    private function document(Company $company, string $type = 'invoice', array $override = []): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, $override + ['type' => $type, 'issue_date' => '2026-10-22', 'due_date' => '2026-11-22',
            'currency' => 'NGN', 'exchange_rate' => '1', 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Security Buyer'],
            'lines' => [['description' => 'Synthetic security service', 'quantity' => '1', 'unit_price_minor' => 10000]]]);
    }

    private function review(BusinessDocument $document, Signatory $signatory): array
    {
        return $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertOk()->json();
    }

    private function confirm(BusinessDocument $document, Signatory $signatory, array $review)
    {
        return $this->postJson('/documents/view/'.$document->id.'/sign', ['signatory_id' => $signatory->id,
            'expected_signature_hash' => $review['hash'], 'facsimile_acknowledged' => true, 'idempotency_key' => (string) Str::uuid()]);
    }

    private function receipt(Company $company, int $balance = 10000): array
    {
        return ['mode' => 'full', 'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'payment_date' => '2026-10-22', 'exchange_rate' => '1', 'expected_balance_minor' => $balance,
            'confirmed' => true, 'notes' => 'Synthetic preserved internal note', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_revoked_or_inactive_signatory_cannot_use_an_earlier_review(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        $document = $this->document($company, 'quote');
        $review = $this->review($document, $signatory);
        $signatory->update(['authorized_user_id' => null]);
        $this->confirm($document, $signatory, $review)->assertForbidden();
        self::assertNull($document->fresh()->signature_confirmation);
        $signatory->update(['authorized_user_id' => $user->id, 'active' => false]);
        $this->confirm($document, $signatory, $review)->assertNotFound();
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame(0, JournalEntry::count());
    }

    public function test_changed_signature_image_bytes_require_a_new_review_and_issued_image_survives_replacement(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        Storage::fake('local');
        $first = UploadedFile::fake()->image('first.png', 24, 24);
        $second = UploadedFile::fake()->image('second.png', 32, 24);
        $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        Storage::disk('local')->put($path, file_get_contents($first->getRealPath()));
        $signatory->update(['signature_path' => $path]);
        $document = $this->document($company, 'quote');
        $review = $this->review($document, $signatory);
        Storage::disk('local')->put($path, file_get_contents($second->getRealPath()));
        $this->confirm($document, $signatory, $review)->assertUnprocessable();
        self::assertNull($document->fresh()->signature_confirmation);
        $fresh = $this->review($document, $signatory);
        self::assertNotSame($review['hash'], $fresh['hash']);
        $this->confirm($document, $signatory, $fresh)->assertRedirect()->assertSessionHasNoErrors();
        $storedImage = $document->fresh()->presentation_snapshot['signatories'][0]['signature_data'];
        Storage::disk('local')->delete($path);
        $signatory->update(['authorized_user_id' => null, 'signature_path' => null]);
        self::assertSame($storedImage, $document->fresh()->presentation_snapshot['signatories'][0]['signature_data']);
        self::assertStringContainsString($storedImage, $this->get('/documents/view/'.$document->id.'/preview')->assertOk()->getContent());
    }

    public function test_signing_is_independent_of_posting_and_does_not_post_in_a_closed_period(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        $document = $this->document($company);
        $review = $this->review($document, $signatory);
        AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '<=', '2026-10-22')->whereDate('ends_on', '>=', '2026-10-22')->update(['status' => 'locked']);
        $this->confirm($document, $signatory, $review)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame($user->id, $document->fresh()->signature_confirmation['user_id']);
        self::assertNull($document->fresh()->posted_at);
        self::assertSame(0, JournalEntry::count());
        self::assertSame(1, DB::table('audit_events')->where('event', 'document.signature_confirmed')->count());
    }

    public function test_signing_and_receipt_routes_reject_foreign_document_even_for_multicompany_member(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        $foreign = Company::create(['name' => 'Other Synthetic Security Tenant', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign, $user);
        $other = $this->document($foreign);
        $this->postJson('/documents/view/'.$other->id.'/sign-review', ['signatory_id' => $signatory->id])->assertNotFound();
        $this->postJson('/documents/view/'.$other->id.'/sign', ['signatory_id' => $signatory->id, 'expected_signature_hash' => str_repeat('a', 64), 'facsimile_acknowledged' => true])->assertNotFound();
        $this->postJson('/documents/view/'.$other->id.'/record-payment', $this->receipt($company))->assertNotFound();
        self::assertSame(0, Payment::count());
    }

    public function test_foreign_currency_receipt_keeps_invoice_rate_and_posts_exact_fx_difference(): void
    {
        [$user, $company] = $this->fixture();
        $document = app(DocumentService::class)->post($this->document($company, 'invoice', ['currency' => 'USD', 'exchange_rate' => '1500']), $user->id);
        $payload = array_replace($this->receipt($company), ['exchange_rate' => '1600']);
        $this->post('/documents/view/'.$document->id.'/record-payment', $payload)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('1500.00000000', $document->fresh()->exchange_rate);
        self::assertSame('1600.00000000', Payment::firstOrFail()->exchange_rate);
        self::assertSame('Synthetic preserved internal note', Payment::firstOrFail()->notes);
        self::assertSame(1000000, (int) DB::table('payment_allocations')->value('fx_gain_loss_minor'));
        self::assertSame('paid', $document->fresh()->status);
        foreach (JournalEntry::with('lines')->get() as $journal) {
            self::assertSame((int) $journal->lines->sum('debit_minor'), (int) $journal->lines->sum('credit_minor'));
        }
        $this->postJson('/documents/view/'.$document->id.'/record-payment', array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        self::assertSame(1, Payment::count());
    }

    public function test_receipt_rejects_foreign_cash_account_missing_confirmation_and_locked_payment_period(): void
    {
        [$user, $company] = $this->fixture();
        $document = app(DocumentService::class)->post($this->document($company), $user->id);
        $foreign = Company::create(['name' => 'Foreign Cash Tenant', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign);
        $foreignCash = Account::where('company_id', $foreign->id)->where('code', '1000')->value('id');
        $this->postJson('/documents/view/'.$document->id.'/record-payment', array_replace($this->receipt($company), ['cash_account_id' => $foreignCash]))->assertNotFound();
        $this->postJson('/documents/view/'.$document->id.'/record-payment', array_replace($this->receipt($company), ['confirmed' => false]))->assertUnprocessable();
        AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '<=', '2026-10-22')->whereDate('ends_on', '>=', '2026-10-22')->update(['status' => 'locked']);
        $this->postJson('/documents/view/'.$document->id.'/record-payment', $this->receipt($company))->assertUnprocessable();
        self::assertSame(0, Payment::count());
        self::assertSame(0, DB::table('payment_allocations')->count());
        self::assertSame(10000, $document->fresh()->balance_minor);
        self::assertSame(1, JournalEntry::count());
    }

    public function test_legacy_document_view_does_not_require_authority_to_apply_current_default_signature_image(): void
    {
        [$user, $company, $signatory] = $this->fixture();
        Storage::fake('local');
        $image = UploadedFile::fake()->image('legacy-default-signature.png', 24, 24);
        $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        Storage::disk('local')->put($path, file_get_contents($image->getRealPath()));
        $signatory->update(['signature_path' => $path, 'authorized_user_id' => null]);
        $document = $this->document($company, 'quote');
        $document->update(['presentation' => null, 'presentation_snapshot' => null, 'customer_snapshot' => null]);
        app(SettingService::class)->set($company->id, 'documents', 'document_defaults', ['signatory_ids' => [$signatory->id]]);
        $user->roles()->wherePivot('company_id', $company->id)->firstOrFail()->permissions()->detach(Permission::where('slug', 'settings.manage')->value('id'));
        $this->get('/documents/view/'.$document->id)->assertOk();
        $this->get('/documents/view/'.$document->id.'/pdf')->assertOk();
        self::assertNull($document->fresh()->presentation_snapshot);
    }
}

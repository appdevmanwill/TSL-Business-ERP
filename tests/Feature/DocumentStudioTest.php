<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRate;
use App\Models\DocumentTemplate;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Signatory;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\AmountInWords;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentService;
use App\Services\Money;
use App\Services\SettingService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class DocumentStudioTest extends TestCase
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
        $user = User::create(['name' => 'Synthetic Studio Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'synthetic-local-only', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Studio Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);

        return [$user, $company];
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Customer',
            'address' => 'Synthetic address', 'contact_person' => 'Synthetic Buyer', 'email' => 'buyer@example.test', 'phone' => '', 'tax_id' => ''],
            'issue_date' => '2026-10-22', 'due_date' => '2026-11-21', 'currency' => 'NGN', 'exchange_rate' => '1.00000000',
            'lines' => [['description' => 'Synthetic service', 'quantity' => '1', 'unit_price' => '100.00', 'discount_rate' => '0']]], $overrides);
    }

    private function create(Company $company, string $type = 'invoice', array $overrides = [], ?int $userId = null): BusinessDocument
    {
        $data = $this->payload($overrides);
        $data['type'] = $type;
        $data['lines'] = array_map(fn ($line) => $line + ['unit_price_minor' => Money::fromDecimal($line['unit_price'])], $data['lines']);

        return app(DocumentService::class)->create($company->id, $data, $userId);
    }

    public function test_preview_is_side_effect_free_and_uses_the_authoritative_financial_engine(): void
    {
        [$user, $company] = $this->fixture();
        $tax = TaxCode::where('company_id', $company->id)->firstOrFail();
        $before = [BusinessDocument::count(), Contact::count(), DB::table('audit_events')->count(), DB::table('number_sequences')->sum('next_number')];
        $payload = $this->payload(['save_customer' => true, 'lines' => [[
            'description' => 'Synthetic taxable service', 'quantity' => '3', 'unit_price' => '0.13', 'discount_rate' => '0.1', 'tax_code_id' => $tax->id]],
            'payment_terms' => ['mode' => 'percentage', 'text' => 'Synthetic terms', 'stages' => [
                ['label' => 'Advance', 'percentage' => '70'], ['label' => 'Balance', 'percentage' => '30']]]]);
        $response = $this->postJson('/documents/quote/preview', $payload)->assertOk()
            ->assertJsonPath('subtotal_minor', 35)->assertJsonPath('tax_minor', 3)->assertJsonPath('total_minor', 38)
            ->assertJsonPath('payment_schedule.0.amount_minor', 27)->assertJsonPath('payment_schedule.1.amount_minor', 11);
        self::assertStringContainsString('Quotation', $response->json('html'));
        self::assertStringContainsString('DRAFT PREVIEW', $response->json('html'));
        self::assertSame($before, [BusinessDocument::count(), Contact::count(), DB::table('audit_events')->count(), DB::table('number_sequences')->sum('next_number')]);
        $document = $this->create($company, 'quote', $payload, $user->id);
        self::assertSame($document->total_minor, $response->json('total_minor'));
        self::assertSame(1, Contact::count());
    }

    public function test_manual_customer_can_be_saved_and_updated_without_duplicate_contacts(): void
    {
        [$user, $company] = $this->fixture();
        $this->post('/documents/invoice', $this->payload(['save_customer' => true]))->assertRedirect()->assertSessionHasNoErrors();
        $document = BusinessDocument::firstOrFail();
        self::assertNotNull($document->contact_id);
        self::assertSame('Synthetic Buyer', $document->customer_snapshot['contact_person']);
        $this->put('/documents/view/'.$document->id, $this->payload(['save_customer' => true]))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1, Contact::count());
        self::assertSame($document->number, $document->fresh()->number);
    }

    public function test_manual_customer_is_available_without_contact_management_but_saving_is_forbidden(): void
    {
        [$user, $company] = $this->fixture();
        $permission = Permission::where('slug', 'contacts.manage')->firstOrFail();
        $user->roles()->wherePivot('company_id', $company->id)->firstOrFail()->permissions()->detach($permission->id);
        $this->post('/documents/quote', $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        self::assertNull(BusinessDocument::firstOrFail()->contact_id);
        $this->post('/documents/quote', $this->payload(['save_customer' => true]))->assertForbidden();
        self::assertSame(1, BusinessDocument::count());
        self::assertSame(0, Contact::count());
    }

    public function test_percentage_validation_layout_validation_and_cross_tenant_selections_fail_atomically(): void
    {
        [$user, $company] = $this->fixture();
        $this->postJson('/documents/quote/preview', $this->payload(['payment_terms' => ['mode' => 'percentage', 'stages' => [
            ['label' => 'Advance', 'percentage' => '70'], ['label' => 'Balance', 'percentage' => '40']]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_terms.stages');
        $this->postJson('/documents/quote/preview', $this->payload(['presentation' => ['css' => 'unsafe']]))
            ->assertUnprocessable()->assertJsonValidationErrors('presentation');
        $this->postJson('/documents/quote/preview', $this->payload(['presentation' => ['columns' => [
            ['key' => 'description', 'label' => 'Description', 'visible' => true], ['key' => 'amount', 'label' => 'Amount', 'visible' => false]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('presentation.columns');
        $foreign = Company::create(['name' => 'Foreign Synthetic Tenant', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign);
        $account = Account::where('company_id', $foreign->id)->where('code', '1000')->firstOrFail();
        $bank = BankAccount::create(['company_id' => $foreign->id, 'ledger_account_id' => $account->id, 'name' => 'Foreign bank', 'currency' => 'NGN']);
        $signatory = Signatory::create(['company_id' => $foreign->id, 'name' => 'Foreign signatory', 'active' => true]);
        foreach ([['bank_account_ids' => [$bank->id]], ['signatory_ids' => [$signatory->id]]] as $override) {
            $this->postJson('/documents/quote/preview', $this->payload($override))->assertUnprocessable();
        }
        $contact = Contact::create(['company_id' => $foreign->id, 'type' => 'customer', 'name' => 'Foreign customer']);
        $this->postJson('/documents/quote/preview', $this->payload(['contact_mode' => 'existing', 'contact_id' => $contact->id]))->assertNotFound();
        self::assertSame(0, BusinessDocument::count());
    }

    public function test_selected_bank_signatory_customer_company_and_image_snapshots_survive_later_master_changes(): void
    {
        [$user, $company] = $this->fixture();
        Storage::fake('local');
        $image = UploadedFile::fake()->image('synthetic.png', 20, 20);
        $bytes = file_get_contents($image->getRealPath());
        $logo = 'companies/'.$company->id.'/branding/'.Str::uuid().'.png';
        $signature = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $letterhead = 'companies/'.$company->id.'/documents/letterhead/'.Str::uuid().'.png';
        foreach ([$logo, $signature, $letterhead] as $path) {
            Storage::disk('local')->put($path, $bytes);
        }
        $company->update(['logo_path' => $logo, 'tin' => 'SYNTHETIC-TIN']);
        app(SettingService::class)->set($company->id, 'documents', 'document_letterhead_path', $letterhead);
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Original Customer']);
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'name' => 'Original Account', 'bank_name' => 'Original Bank', 'account_number' => '0000000011', 'currency' => 'NGN']);
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Original Signatory', 'title' => 'Director', 'signature_path' => $signature]);
        $document = $this->create($company, 'invoice', ['contact_mode' => 'existing', 'contact_id' => $contact->id,
            'bank_account_ids' => [$bank->id], 'signatory_ids' => [$signatory->id]], $user->id);
        $document = app(DocumentService::class)->post($document, $user->id);
        $renderer = app(DocumentPresentationService::class);
        $original = $renderer->html($document);
        $company->update(['name' => 'Changed Company', 'logo_path' => null]);
        $contact->update(['name' => 'Changed Customer']);
        $bank->update(['bank_name' => 'Changed Bank', 'account_number' => '9999999999']);
        $signatory->update(['name' => 'Changed Signatory', 'signature_path' => null]);
        foreach ([$logo, $signature, $letterhead] as $path) {
            Storage::disk('local')->delete($path);
        }
        self::assertSame($original, $renderer->html($document->fresh('lines')));
        self::assertStringContainsString('Original Customer', $original);
        self::assertStringContainsString('Original Bank', $original);
        self::assertStringContainsString('data:image/png;base64,', $original);
        self::assertStringNotContainsString('facsimiles', $original);
        self::assertStringNotContainsString('Pending Signature', $original);
        self::assertStringContainsString('class="signature-line"', $original);
        self::assertStringNotContainsString('Original Signatory', $original);
        $this->get('/documents/view/'.$document->id.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_draft_update_recalculates_but_finalised_document_rejects_changes(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->create($company, 'invoice', [], $user->id);
        $this->put('/documents/view/'.$document->id, $this->payload(['lines' => [
            ['description' => 'Updated service', 'quantity' => '2', 'unit_price' => '125.50']]]))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(25100, $document->fresh()->total_minor);
        self::assertSame(1, $document->lines()->count());
        $this->get('/documents/view/'.$document->id.'/edit')->assertOk();
        app(DocumentService::class)->post($document, $user->id);
        $this->putJson('/documents/view/'.$document->id, $this->payload())->assertUnprocessable();
        self::assertSame(25100, $document->fresh()->total_minor);
    }

    public function test_quote_and_proforma_approval_and_conversion_preserve_nonposting_then_balanced_invoice(): void
    {
        [$user, $company] = $this->fixture();
        $service = app(DocumentService::class);
        foreach (['quote', 'proforma'] as $type) {
            $source = $service->post($this->create($company, $type, [], $user->id), $user->id);
            self::assertSame('approved', $source->status);
            self::assertFalse(JournalEntry::where('source_type', 'business_document')->where('source_id', $source->id)->exists());
            $invoice = $service->convertToInvoice($source, $user->id);
            self::assertSame('draft', $invoice->status);
            self::assertSame($source->id, $invoice->converted_from_document_id);
            self::assertNull($invoice->source_document_id);
            self::assertSame($source->customer_snapshot, $invoice->customer_snapshot);
            self::assertSame('', $invoice->presentation['layout']['title']);
            self::assertStringContainsString('<div class="document-type">Sales Invoice</div>', app(DocumentPresentationService::class)->html($invoice));
            self::assertSame($source->total_minor, $invoice->total_minor);
            try {
                $service->convertToInvoice($source, $user->id);
                self::fail('Duplicate conversion succeeded.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('already', $exception->getMessage());
            }
            $invoice = $service->post($invoice, $user->id);
            $journal = JournalEntry::where('source_type', 'business_document')->where('source_id', $invoice->id)->firstOrFail();
            self::assertSame($journal->lines()->sum('debit_minor'), $journal->lines()->sum('credit_minor'));
            try {
                $service->post($invoice, $user->id);
                self::fail('Duplicate posting succeeded.');
            } catch (DomainException) {
                self::assertSame(1, JournalEntry::where('source_type', 'business_document')->where('source_id', $invoice->id)->count());
            }
        }
    }

    public function test_duplication_creates_new_number_without_posting_payment_or_finalisation_state(): void
    {
        [$user, $company] = $this->fixture();
        $service = app(DocumentService::class);
        $source = $service->post($this->create($company, 'invoice', [], $user->id), $user->id);
        $draft = $service->duplicate($source, $user->id);
        self::assertNotSame($source->number, $draft->number);
        self::assertSame('draft', $draft->status);
        self::assertNull($draft->posted_at);
        self::assertNull($draft->posted_by);
        self::assertNull($draft->converted_from_document_id);
        self::assertArrayNotHasKey('finalized_at', $draft->presentation_snapshot);
        self::assertSame(0, $draft->allocations()->count());
        self::assertSame(1, JournalEntry::count());
        self::assertSame($source->total_minor, $draft->balance_minor);
    }

    public function test_document_export_edit_duplicate_and_conversion_respect_tenant_and_permissions(): void
    {
        [$user, $company] = $this->fixture();
        $source = $this->create($company, 'quote');
        $foreign = Company::create(['name' => 'Foreign Tenant', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign);
        $other = $this->create($foreign, 'invoice');
        foreach (['preview', 'pdf', 'edit'] as $action) {
            $this->get('/documents/view/'.$other->id.'/'.$action)->assertNotFound();
        }
        foreach (['duplicate', 'convert'] as $action) {
            $this->post('/documents/view/'.$other->id.'/'.$action)->assertNotFound();
        }
        $permission = Permission::where('slug', 'documents.view')->firstOrFail();
        $user->roles()->wherePivot('company_id', $company->id)->firstOrFail()->permissions()->detach($permission->id);
        $this->get('/documents/view/'.$source->id.'/pdf')->assertForbidden();
        $this->post('/documents/view/'.$source->id.'/duplicate')->assertForbidden();
        $this->post('/documents/view/'.$source->id.'/convert')->assertForbidden();
    }

    public function test_currency_history_prefills_by_issue_date_without_changing_saved_or_posted_rate(): void
    {
        [$user, $company] = $this->fixture();
        foreach ([['2026-10-01', '1500'], ['2026-11-01', '1600']] as [$date, $rate]) {
            CurrencyRate::create([
                'company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD', 'rate' => $rate, 'effective_date' => $date, 'active' => true]);
        }
        $document = $this->create($company, 'invoice', ['currency' => 'USD', 'exchange_rate' => null], $user->id);
        self::assertSame('1500.00000000', $document->exchange_rate);
        app(DocumentService::class)->post($document, $user->id);
        CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD', 'rate' => '1700', 'effective_date' => '2026-10-22', 'active' => true]);
        self::assertSame('1500.00000000', $document->fresh()->exchange_rate);
        self::assertSame(15000000, $document->fresh()->metadata['base_total_minor']);
    }

    public function test_template_custom_columns_order_plain_text_and_pdf_are_real_and_consistent(): void
    {
        [$user, $company] = $this->fixture();
        $layout = app(DocumentPresentationService::class)->defaults('quote');
        $layout['custom_columns'] = [['key' => 'serial', 'label' => 'Serial']];
        array_splice($layout['columns'], 1, 0, [['key' => 'custom:serial', 'label' => 'Serial', 'visible' => true]]);
        $layout['blocks'] = array_reverse($layout['blocks']);
        $template = DocumentTemplate::create(['company_id' => $company->id, 'name' => 'Synthetic Quote', 'version' => 1, 'schema' => $layout]);
        $document = $this->create($company, 'quote', ['template_id' => $template->id, 'presentation' => $layout, 'notes' => '<script>alert(1)</script>',
            'lines' => [['description' => 'Synthetic item', 'quantity' => '1', 'unit_price' => '100.00', 'custom_values' => ['serial' => 'SYNTHETIC-001']]]], $user->id);
        $html = $this->get('/documents/view/'.$document->id.'/preview')->assertOk()->getContent();
        self::assertStringContainsString('SYNTHETIC-001', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertSame('signatories', $document->presentation['layout']['blocks'][0]['key']);
        $pdf = $this->get('/documents/view/'.$document->id.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $pdf->getContent());
        $text = (new Parser)->parseContent($pdf->getContent())->getText();
        self::assertStringContainsString('SYNTHETIC-001', $text);
        self::assertStringContainsString('100.00', $text);
    }

    public function test_amount_in_words_and_money_output_are_exact_at_large_values_for_all_supported_currencies(): void
    {
        [$user, $company] = $this->fixture();
        $words = app(AmountInWords::class);
        self::assertSame('Zero Naira Only', $words->format(0, 'NGN'));
        self::assertSame('One Naira and One Kobo Only', $words->format(101, 'NGN'));
        self::assertSame('One Hundred and Five Pounds Sterling and Nine Pence Only', $words->format(10509, 'GBP'));
        foreach (['NGN', 'USD', 'GBP', 'EUR', 'CAD', 'AUD', 'GHS', 'ZAR', 'KES', 'EGP', 'CHF'] as $currency) {
            self::assertStringEndsWith('Only', $words->format(Money::MAX_MINOR, $currency));
        }
        $document = $this->create($company, 'quote', ['lines' => [['description' => 'Large synthetic item', 'quantity' => '1', 'unit_price' => '90071992547409.91']]]);
        self::assertStringContainsString('90,071,992,547,409.91', app(DocumentPresentationService::class)->html($document));
    }

    public function test_saved_draft_preview_and_save_keep_the_same_customer_snapshot_and_revision(): void
    {
        [$user, $company] = $this->fixture();
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Original Customer']);
        $document = $this->create($company, 'quote', ['contact_mode' => 'existing', 'contact_id' => $contact->id]);
        $revision = $document->fresh()->draftRevision();
        $contact->update(['name' => 'Changed Master Name']);
        $payload = $this->payload(['contact_mode' => 'existing', 'contact_id' => $contact->id, 'expected_revision' => $revision]);
        $response = $this->postJson('/documents/view/'.$document->id.'/preview', $payload)->assertOk();
        self::assertStringContainsString('Original Customer', $response->json('html'));
        self::assertStringNotContainsString('Changed Master Name', $response->json('html'));
        $this->put('/documents/view/'.$document->id, $payload)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('Original Customer', $document->fresh()->customer_snapshot['name']);
        $this->putJson('/documents/view/'.$document->id, $payload)->assertUnprocessable()->assertJsonPath('message',
            'This draft changed in another session. Reload it before previewing or saving further changes.');
        $this->postJson('/documents/view/'.$document->id.'/preview', $payload)->assertUnprocessable();
    }

    public function test_tax_configuration_changes_after_preview_cannot_silently_change_create_or_update_totals(): void
    {
        [$user, $company] = $this->fixture();
        $tax = TaxCode::where('company_id', $company->id)->firstOrFail();
        $payload = $this->payload(['save_customer' => true, 'lines' => [[
            'description' => 'Synthetic taxable item', 'quantity' => '1', 'unit_price' => '100.00', 'tax_code_id' => $tax->id]]]);
        $preview = $this->postJson('/documents/invoice/preview', $payload)->assertOk();
        $payload['expected_calculation_hash'] = $preview->json('calculation_hash');
        $tax->update(['rate' => '0.100000']);
        $this->postJson('/documents/invoice', $payload)->assertUnprocessable();
        self::assertSame(0, BusinessDocument::count());
        self::assertSame(0, Contact::count());
        $document = $this->create($company, 'invoice', ['lines' => $payload['lines']]);
        $preview = $this->postJson('/documents/view/'.$document->id.'/preview', $payload)->assertOk();
        $payload['expected_calculation_hash'] = $preview->json('calculation_hash');
        $tax->update(['rate' => '0.120000']);
        $this->putJson('/documents/view/'.$document->id, $payload)->assertUnprocessable();
        self::assertSame(11000, $document->fresh()->total_minor);
        self::assertSame(0, Contact::count());
    }

    public function test_disabled_currency_rejects_an_explicit_manual_rate_but_preserves_old_documents(): void
    {
        [$user, $company] = $this->fixture();
        $existing = $this->create($company, 'invoice', ['currency' => 'USD', 'exchange_rate' => '1500']);
        app(SettingService::class)->set($company->id, 'documents', 'document_enabled_currencies', ['NGN']);
        $this->postJson('/documents/invoice/preview', $this->payload(['currency' => 'USD', 'exchange_rate' => '1500']))->assertUnprocessable();
        self::assertSame('1500.00000000', $existing->fresh()->exchange_rate);
        $this->get('/documents/view/'.$existing->id.'/pdf')->assertOk();
    }

    public function test_copy_omits_inactive_presentation_selections_and_surfaces_review_warning(): void
    {
        [$user, $company] = $this->fixture();
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'name' => 'Synthetic Bank', 'currency' => 'NGN']);
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic Signatory', 'active' => true]);
        $source = $this->create($company, 'quote', ['bank_account_ids' => [$bank->id], 'signatory_ids' => [$signatory->id]]);
        $bank->update(['active' => false]);
        $signatory->update(['active' => false]);
        $draft = app(DocumentService::class)->duplicate($source, $user->id);
        self::assertSame([], $draft->presentation['bank_account_ids']);
        self::assertSame([], $draft->presentation['signatory_ids']);
        self::assertStringContainsString('omitted', $draft->metadata['clone_warning']);
        $this->get('/documents/view/'.$draft->id.'/edit')->assertOk();
        $this->postJson('/documents/view/'.$draft->id.'/preview', $this->payload())->assertOk()
            ->assertJson(fn ($json) => $json->where('warnings', fn ($warnings) => collect($warnings)->contains(fn ($warning) => str_contains($warning, 'omitted')))->etc());
    }

    public function test_bill_studio_edit_duplicate_and_pdf_preserve_document_type(): void
    {
        [$user, $company] = $this->fixture();
        $bill = $this->create($company, 'bill');
        $this->get('/documents/view/'.$bill->id.'/edit')->assertOk();
        $this->post('/documents/view/'.$bill->id.'/duplicate', ['idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->put('/documents/view/'.$bill->id, $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(2, BusinessDocument::where('type', 'bill')->count());
        $this->get('/documents/view/'.$bill->id.'/pdf')->assertOk();
    }

    public function test_inactive_source_financial_setup_prevents_silent_tax_removal_on_conversion(): void
    {
        [$user, $company] = $this->fixture();
        $tax = TaxCode::where('company_id', $company->id)->firstOrFail();
        $source = $this->create($company, 'quote', ['lines' => [['description' => 'Synthetic item', 'quantity' => '1',
            'unit_price' => '100.00', 'tax_code_id' => $tax->id]]]);
        $source = app(DocumentService::class)->post($source, $user->id);
        $tax->update(['active' => false]);
        $this->postJson('/documents/view/'.$source->id.'/convert')->assertUnprocessable();
        self::assertSame(1, BusinessDocument::count());
        self::assertSame(0, JournalEntry::count());
        $this->get('/documents/view/'.$source->id.'/pdf')->assertOk();
    }

    public function test_manual_customer_mode_does_not_retain_an_unrelated_selected_contact(): void
    {
        [$user, $company] = $this->fixture();
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Previous selected customer']);
        $this->post('/documents/quote', $this->payload(['contact_id' => $contact->id]))->assertRedirect();
        $document = BusinessDocument::latest('id')->firstOrFail();
        self::assertNull($document->contact_id);
        self::assertSame('Synthetic Customer', $document->customer_snapshot['name']);
        self::assertSame(1, Contact::count());
        $linked = $this->create($company, 'quote', ['contact_mode' => 'existing', 'contact_id' => $contact->id]);
        $copy = app(DocumentService::class)->duplicate($linked, $user->id);
        self::assertSame($contact->id, $copy->contact_id, 'Explicit source duplication retains its verified customer linkage.');

    }

    public function test_unsaved_pdf_proof_is_real_nonposting_and_does_not_reserve_a_number(): void
    {
        [$user, $company] = $this->fixture();
        $before = DB::table('number_sequences')->sum('next_number');
        $response = $this->post('/documents/quote/preview.pdf', $this->payload())->assertOk();
        self::assertStringStartsWith('%PDF-', $response->getContent());
        $text = (new Parser)->parseContent($response->getContent())->getText();
        self::assertStringContainsString('DRAFT PREVIEW', $text);
        self::assertStringContainsString('Synthetic Customer', $text);
        self::assertSame(0, BusinessDocument::count());
        self::assertSame(0, Contact::count());
        self::assertSame(0, JournalEntry::count());
        self::assertEquals($before, DB::table('number_sequences')->sum('next_number'));
        $foreign = Company::create(['name' => 'Foreign PDF company', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign);
        $document = $this->create($foreign, 'quote');
        $this->post('/documents/view/'.$document->id.'/preview.pdf', $this->payload())->assertNotFound();
    }

    public function test_changed_company_presentation_requires_a_fresh_preview_before_saving(): void
    {
        [$user, $company] = $this->fixture();
        $payload = $this->payload();
        $preview = $this->postJson('/documents/quote/preview', $payload)->assertOk();
        $payload['expected_presentation_hash'] = $preview->json('presentation_hash');
        $company->update(['name' => 'Changed master company identity']);
        $this->postJson('/documents/quote', $payload)->assertUnprocessable();
        self::assertSame(0, BusinessDocument::count());
        $preview = $this->postJson('/documents/quote/preview', $this->payload())->assertOk();
        $payload['expected_presentation_hash'] = $preview->json('presentation_hash');
        $this->post('/documents/quote', $payload)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1, BusinessDocument::count());
    }

    public function test_legacy_output_prominently_identifies_reconstructed_presentation(): void
    {
        [$user, $company] = $this->fixture();
        $document = app(DocumentService::class)->post($this->create($company, 'quote'), $user->id);
        $document->update(['customer_snapshot' => null, 'presentation_snapshot' => null, 'presentation' => null]);
        $this->get('/documents/view/'.$document->id.'/preview')->assertOk()->assertSee('Legacy document:');
        $response = $this->get('/documents/view/'.$document->id.'/pdf')->assertOk();
        $text = (new Parser)->parseContent($response->getContent())->getText();
        self::assertStringContainsString('Legacy document:', $text);
        self::assertStringContainsString('historical presentation is not verified', $text);
        self::assertSame(0, JournalEntry::count());
    }
}

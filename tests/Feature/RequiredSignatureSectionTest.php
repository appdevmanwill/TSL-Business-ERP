<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\DocumentTemplate;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentService;
use App\Services\DocumentSettingsService;
use App\Services\SettingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

final class RequiredSignatureSectionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 24)->startOfDay());
        $user = User::create(['name' => 'Synthetic Mandatory Signature Owner', 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Signature Company', 'slug' => Str::lower(Str::random(16)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);

        return [$user, $company];
    }

    private function hiddenLayout(): array
    {
        return ['blocks' => [['key' => 'notes', 'visible' => false, 'align' => 'left'],
            ['key' => 'signatories', 'visible' => false, 'align' => 'right'],
            ['key' => 'terms', 'visible' => true, 'align' => 'center']]];
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Buyer'], 'issue_date' => '2026-10-24',
            'currency' => 'NGN', 'exchange_rate' => '1', 'presentation' => $this->hiddenLayout(),
            'lines' => [['description' => 'Synthetic supplied service', 'quantity' => '1', 'unit_price' => '100.00']]];
    }

    private function document(Company $company, User $user, array $extra = []): BusinessDocument
    {
        $data = $this->payload($extra);
        $data['type'] = $extra['type'] ?? 'invoice';
        $data['lines'] = [['description' => 'Synthetic supplied service', 'quantity' => '1', 'unit_price_minor' => 10000]];

        return app(DocumentService::class)->create($company->id, $data, $user->id);
    }

    private function assertPending(string $html, bool $draft = true): void
    {
        self::assertSame(1, substr_count($html, '<h2>Acceptance &amp; authorised signature</h2>'));
        self::assertStringContainsString('class="signature-line"', $html);
        if ($draft) {
            self::assertStringContainsString('Pending Signature', $html);
        } else {
            self::assertStringNotContainsString('Pending Signature', $html);
        }
        self::assertStringNotContainsString('alt="Authorised signature"', $html);
        self::assertStringNotContainsString('Synthetic Explicit Signer', $html);
    }

    public function test_normalizer_always_keeps_one_acceptance_block_and_preserves_order_alignment_and_other_visibility(): void
    {
        $service = app(DocumentPresentationService::class);
        foreach (array_keys(DocumentPresentationService::TITLES) as $type) {
            $normalized = $service->normalize($this->hiddenLayout(), $type);
            self::assertSame(['notes', 'signatories', 'terms'], array_column($normalized['blocks'], 'key'));
            self::assertSame(['key' => 'signatories', 'visible' => true, 'align' => 'right'], $normalized['blocks'][1]);
            self::assertFalse($normalized['blocks'][0]['visible']);
            foreach ([[], ['blocks' => []], ['blocks' => [['key' => 'notes', 'visible' => false, 'align' => 'center']]]] as $input) {
                $blocks = $service->normalize($input, $type)['blocks'];
                $signature = array_values(array_filter($blocks, fn ($block) => $block['key'] === 'signatories'));
                self::assertSame([['key' => 'signatories', 'visible' => true, 'align' => 'left']], $signature);
            }
        }
    }

    public function test_direct_preview_and_creation_requests_cannot_hide_the_unsigned_acceptance_section(): void
    {
        $this->fixture();
        $payload = $this->payload();
        $preview = $this->postJson('/documents/invoice/preview', $payload)->assertOk()->json();
        $this->assertPending($preview['html']);
        self::assertSame(0, BusinessDocument::count());
        $this->post('/documents/invoice', $payload + ['idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $document = BusinessDocument::firstOrFail();
        self::assertTrue($document->presentation['layout']['blocks'][1]['visible']);
        self::assertNull($document->signature_confirmation);
        $this->assertPending($this->get('/documents/view/'.$document->id.'/preview')->assertOk()->getContent());
        self::assertSame(0, JournalEntry::count());
        self::assertSame(0, Payment::count());
    }

    public function test_settings_and_template_write_endpoints_cannot_persist_a_hidden_acceptance_option(): void
    {
        [, $company] = $this->fixture();
        $base = '/admin/settings/documents';
        $defaults = app(DocumentSettingsService::class)->defaults($company->id);
        $defaults['presentation'] = $this->hiddenLayout();
        $this->put($base.'/defaults', ['defaults' => $defaults])->assertRedirect()->assertSessionHasNoErrors();
        self::assertTrue(app(SettingService::class)->get($company->id, 'document_defaults')['presentation']['blocks'][1]['visible']);
        $this->post($base.'/templates', ['name' => 'Mandatory Signature Template', 'schema' => $this->hiddenLayout()])->assertRedirect()->assertSessionHasNoErrors();
        $template = DocumentTemplate::firstOrFail();
        self::assertTrue($template->schema['blocks'][1]['visible']);
        $this->put($base.'/templates/'.$template->id, ['name' => $template->name, 'schema' => ['blocks' => []]])->assertRedirect()->assertSessionHasNoErrors();
        $latest = DocumentTemplate::latest('version')->firstOrFail();
        $blocks = $latest->schema['blocks'];
        self::assertCount(1, $blocks);
        self::assertSame('signatories', $blocks[0]['key']);
        self::assertTrue($blocks[0]['visible']);
        self::assertSame('left', $blocks[0]['align']);
        self::assertSame(2, $latest->version);
    }

    public function test_legacy_templates_and_imported_defaults_normalize_on_read_without_rewriting_historical_json(): void
    {
        [$user, $company] = $this->fixture();
        $legacy = $this->hiddenLayout();
        $template = DocumentTemplate::create(['company_id' => $company->id, 'name' => 'Legacy hidden signature', 'version' => 1, 'schema' => $legacy, 'active' => true]);
        // MySQL may canonicalise JSON object-key order at storage time. Compare
        // the stored representation before/after reading to prove no rewrite.
        $storedTemplateSchema = $template->fresh()->getRawOriginal('schema');
        $defaults = app(DocumentSettingsService::class)->defaults($company->id);
        $defaults['template_id'] = $template->id;
        $defaults['presentation'] = $legacy;
        app(SettingService::class)->set($company->id, 'documents', 'document_defaults', $defaults);
        $options = app(DocumentSettingsService::class)->options($company->id);
        self::assertTrue($options['defaults']['presentation']['blocks'][1]['visible']);
        self::assertTrue($options['templates'][0]['schema']['blocks'][1]['visible']);
        self::assertSame($storedTemplateSchema, $template->fresh()->getRawOriginal('schema'));
        self::assertFalse($template->fresh()->schema['blocks'][1]['visible']);
        self::assertFalse(app(SettingService::class)->get($company->id, 'document_defaults')['presentation']['blocks'][1]['visible']);
        $document = $this->document($company, $user, ['template_id' => $template->id]);
        $this->assertPending(app(DocumentPresentationService::class)->html($document));
        self::assertNull($document->signature_confirmation);
    }

    public function test_historical_saved_and_reconstructed_documents_render_acceptance_even_with_false_or_missing_block(): void
    {
        [$user, $company] = $this->fixture();
        foreach ([$this->hiddenLayout(), ['blocks' => []], ['blocks' => [['key' => 'terms', 'visible' => true, 'align' => 'left']]]] as $layout) {
            $document = $this->document($company, $user);
            app(DocumentService::class)->post($document, $user->id);
            $presentation = $document->presentation;
            $presentation['layout'] = app(DocumentPresentationService::class)->defaults('invoice');
            $presentation['layout']['blocks'] = $layout['blocks'];
            $document->update(['presentation' => $presentation]);
            $stored = $document->fresh()->getRawOriginal('presentation');
            $this->assertPending(app(DocumentPresentationService::class)->html($document->fresh()), false);
            self::assertSame($stored, $document->fresh()->getRawOriginal('presentation'));
            $document->update(['presentation_snapshot' => null]);
            $this->assertPending(app(DocumentPresentationService::class)->html($document->fresh()), false);
            self::assertNull($document->fresh()->signature_confirmation);
        }
    }

    public function test_renderer_itself_cannot_suppress_acceptance_when_given_a_historical_layout_directly(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company, $user);
        $model = app(DocumentPresentationService::class)->viewModel($document);
        foreach ([$this->hiddenLayout()['blocks'], [], [
            ['key' => 'signatories', 'visible' => false, 'align' => 'center'],
            ['key' => 'signatories', 'visible' => false, 'align' => 'left'],
        ]] as $blocks) {
            $model['layout']['blocks'] = $blocks;
            $this->assertPending(view('documents.business', $model)->render());
        }
    }

    public function test_unsigned_pdf_from_legacy_hidden_template_retains_blank_line_and_pending_signature_only(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company, $user);
        $presentation = $document->presentation;
        $presentation['layout']['blocks'] = $this->hiddenLayout()['blocks'];
        $snapshot = $document->presentation_snapshot;
        $snapshot['signatories'] = [['name' => 'Synthetic Explicit Signer', 'signature_data' => 'data:image/png;base64,not-authority']];
        $document->update(['presentation' => $presentation, 'presentation_snapshot' => $snapshot]);
        $html = app(DocumentPresentationService::class)->html($document->fresh(), true);
        $this->assertPending($html);
        $pdf = Pdf::loadHTML($html)->setPaper('a4')->setOptions(['defaultMediaType' => 'print'])->output();
        $text = (new Parser)->parseContent($pdf)->getText();
        self::assertStringContainsString('Acceptance & authorised signature', $text);
        self::assertStringContainsString('Pending Signature', $text);
        self::assertStringNotContainsString('Synthetic Explicit Signer', $text);
        $this->writePdf('required-signature-unsigned.pdf', $pdf);
    }

    public function test_explicit_authorised_signing_still_renders_correct_snapshot_and_fixed_signature_dimensions(): void
    {
        [$user, $company] = $this->fixture();
        Storage::fake('local');
        $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $image = UploadedFile::fake()->image('synthetic-authorised-signature.png', 800, 400);
        Storage::disk('local')->put($path, file_get_contents($image->getRealPath()));
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic Explicit Signer', 'title' => 'Authorised Director', 'authorized_user_id' => $user->id, 'signature_path' => $path, 'active' => true]);
        $document = $this->document($company, $user, ['signatory_ids' => [$signatory->id]]);
        $this->assertPending(app(DocumentPresentationService::class)->html($document));
        $review = $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertOk()->json();
        $this->post('/documents/view/'.$document->id.'/sign', ['signatory_id' => $signatory->id, 'expected_signature_hash' => $review['hash'],
            'facsimile_acknowledged' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $document = $document->fresh('lines');
        self::assertSame('draft', $document->status);
        self::assertSame(0, JournalEntry::count());
        self::assertSame(0, Payment::count());
        self::assertSame($user->id, $document->signature_confirmation['user_id']);
        self::assertSame('authorized_signature', $document->signature_confirmation['kind']);
        $signatory->update(['name' => 'Changed after signing']);
        $presentation = $document->presentation;
        $presentation['layout']['blocks'] = $this->hiddenLayout()['blocks'];
        $document->presentation = $presentation;
        $html = app(DocumentPresentationService::class)->html($document, true);
        self::assertSame(1, substr_count($html, '<h2>Acceptance &amp; authorised signature</h2>'));
        self::assertStringContainsString('Synthetic Explicit Signer', $html);
        self::assertStringNotContainsString('Changed after signing', $html);
        self::assertStringNotContainsString('Pending Signature', $html);
        self::assertStringContainsString('Signed 24 Oct 2026 00:00', $html);
        self::assertSame(1, substr_count($html, 'alt="Authorised signature"'));
        self::assertStringContainsString('width:26.2mm;height:10.6mm', $html);
        $pdf = Pdf::loadHTML($html)->setPaper('a4')->setOptions(['defaultMediaType' => 'print'])->output();
        $text = (new Parser)->parseContent($pdf)->getText();
        self::assertStringContainsString('Synthetic Explicit Signer', $text);
        self::assertStringContainsString('Signed 24 Oct 2026 00:00', $text);
        self::assertStringNotContainsString('Pending Signature', $text);
        $this->writePdf('required-signature-signed.pdf', $pdf);
    }

    private function writePdf(string $filename, string $bytes): void
    {
        $directory = getenv('DOCUMENT_CAMPAIGN_PDF_EVIDENCE');
        if ($directory) {
            if (! is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
            file_put_contents($directory.'/'.$filename, $bytes);
        }
    }
}

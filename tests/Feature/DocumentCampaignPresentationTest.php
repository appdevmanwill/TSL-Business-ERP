<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\DocumentTemplate;
use App\Models\Permission;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentService;
use App\Services\DocumentSettingsService;
use App\Services\Money;
use App\Services\PaymentService;
use App\Services\Portability\PortableSchema;
use App\Services\SettingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

final class DocumentCampaignPresentationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->withoutVite();
        $user = User::create(['name' => 'Synthetic authorised owner', 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => 'Synthetic!Only123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Header Company', 'legal_name' => 'Synthetic Header Limited', 'address' => '42 Synthetic Avenue, Lagos', 'email' => 'synthetic@example.test', 'phone' => '+2340000000000', 'tin' => 'SYNTHETIC-TIN-ONLY', 'vat_number' => 'SYNTHETIC-VAT-ONLY', 'slug' => Str::lower(Str::random(16)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);

        return [$user, $company];
    }

    private function document(Company $company, array $layout = [], int $rows = 1, string $type = 'invoice')
    {
        return app(DocumentService::class)->create($company->id, ['type' => $type, 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Customer'], 'issue_date' => '2026-10-24', 'due_date' => '2026-11-23', 'currency' => 'NGN', 'exchange_rate' => '1', 'presentation' => $layout, 'payment_terms' => ['mode' => 'text', 'text' => 'Net 30', 'stages' => []], 'notes' => 'Thank you for your business.', 'terms' => 'Prices valid for 30 days.', 'lines' => array_map(fn ($i) => ['description' => sprintf('ITEM-%02d Standard synthetic service', $i), 'quantity' => '1', 'unit_price_minor' => 100000], range(1, $rows))]);
    }

    private function image(int $width = 900): string
    {
        $image = imagecreatetruecolor($width, 120);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $white);
        imagestring($image, 5, 12, 45, 'SYNTHETIC HEADER ARTWORK', imagecolorallocate($image, 18, 56, 94));
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($bytes);
    }

    public function test_artwork_replaces_only_company_name_address_email_without_duplication_and_snapshots_survive_changes(): void
    {
        [, $company] = $this->fixture();
        $document = $this->document($company, ['header_mode' => 'artwork_replace']);
        $snapshot = $document->presentation_snapshot;
        $snapshot['letterhead_data'] = $this->image();
        $document->update(['presentation_snapshot' => $snapshot]);
        $company->update(['name' => 'Changed company', 'tin' => 'Changed TIN']);
        $html = app(DocumentPresentationService::class)->html($document->fresh());
        self::assertStringContainsString('Company header artwork', $html);
        foreach (['Synthetic Header Limited', '42 Synthetic Avenue', 'synthetic@example.test', 'Changed company', 'Changed TIN'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html);
        }
        self::assertStringContainsString('SYNTHETIC-TIN-ONLY', $html);
        self::assertStringContainsString('SYNTHETIC-VAT-ONLY', $html);
        $missing = $this->document($company, ['header_mode' => 'artwork_replace']);
        self::assertStringContainsString('Changed company', app(DocumentPresentationService::class)->html($missing));
        self::assertStringContainsString('Header artwork is unavailable', implode(' ', app(DocumentPresentationService::class)->viewModel($missing)['warnings']));
    }

    public function test_header_alignment_renders_in_both_modes_and_survives_portable_schema(): void
    {
        [, $company] = $this->fixture();
        foreach (['standard', 'artwork_replace'] as $mode) {
            foreach (['left', 'center', 'right'] as $align) {
                $document = $this->document($company, ['header_mode' => $mode, 'letterhead_align' => $align, 'title' => 'Installation scope']);
                $snapshot = $document->presentation_snapshot;
                $snapshot['letterhead_data'] = $this->image(360);
                $document->update(['presentation_snapshot' => $snapshot]);
                $html = app(DocumentPresentationService::class)->html($document, true);
                self::assertStringContainsString('class="letterhead-wrap letterhead-'.$align.'"', $html);
                $renderer = Pdf::loadHTML($html)->setPaper('a4');
                $pdf = $renderer->output(['compress' => 0]);
                self::assertStringStartsWith('%PDF-', $pdf);
                self::assertSame(1, preg_match('/q\s+([0-9.]+) 0 0 ([0-9.]+) ([0-9.]+) ([0-9.]+) cm \/I[0-9]+ Do/', $pdf, $position));
                $pageWidth = $renderer->getCanvas()->get_width();
                $expectedLeft = match ($align) {
                    'left' => 10 * 72 / 25.4,
                    'right' => $pageWidth - 10 * 72 / 25.4 - (float) $position[1],
                    default => ($pageWidth - (float) $position[1]) / 2,
                };
                self::assertEqualsWithDelta($expectedLeft, (float) $position[3], 1.0, 'Actual PDF artwork position: '.$mode.' '.$align);
                if ($directory = getenv('DOCUMENT_CAMPAIGN_PDF_EVIDENCE')) {
                    file_put_contents($directory.'/artwork-alignment-'.$mode.'-'.$align.'.pdf', $pdf);
                }
                $portable = PortableSchema::sanitize('document_templates', ['name' => 'Alignment', 'version' => 1, 'active' => true, 'schema' => $document->presentation['layout']]);
                self::assertSame($align, $portable['schema']['letterhead_align']);
                self::assertSame([], PortableSchema::validateRow('document_templates', $portable));
            }
        }
    }

    public function test_tin_vat_and_each_company_field_are_independently_configurable_and_legacy_combined_flags_have_safe_defaults(): void
    {
        [, $company] = $this->fixture();
        foreach ([[true, false], [false, true], [true, true], [false, false]] as [$tin, $vat]) {
            $document = $this->document($company, ['tin_visible' => $tin, 'vat_visible' => $vat]);
            $html = app(DocumentPresentationService::class)->html($document);
            self::assertSame($tin, str_contains($html, 'SYNTHETIC-TIN-ONLY'));
            self::assertSame($vat, str_contains($html, 'SYNTHETIC-VAT-ONLY'));
        }
        $legacy = app(DocumentPresentationService::class)->normalize(['tax_identity_visible' => false]);
        self::assertFalse($legacy['tin_visible']);
        self::assertFalse($legacy['vat_visible']);
        $independent = app(DocumentPresentationService::class)->normalize(['tax_identity_visible' => false, 'tin_visible' => true]);
        self::assertTrue($independent['tin_visible']);
        self::assertFalse($independent['vat_visible']);
        $hidden = $this->document($company, ['company_name_visible' => false, 'address_visible' => false, 'email_visible' => false, 'phone_visible' => false]);
        $html = app(DocumentPresentationService::class)->html($hidden);
        foreach (['Synthetic Header Limited', 'Synthetic Header Company', '42 Synthetic Avenue', 'synthetic@example.test', '+2340000000000'] as $value) {
            self::assertStringNotContainsString($value, $html);
        }
    }

    public function test_document_type_is_beside_customer_and_custom_title_is_above_items_and_total_only_in_summary(): void
    {
        [, $company] = $this->fixture();
        foreach (array_keys(DocumentPresentationService::TITLES) as $type) {
            $document = $this->document($company, ['title' => 'Optional custom title']);
            $document->type = $type;
            $html = app(DocumentPresentationService::class)->html($document);
            $heading = '<h1>Optional custom title</h1>';
            self::assertStringContainsString('<div class="document-type">'.DocumentPresentationService::TITLES[$type].'</div>', $html);
            self::assertStringContainsString($heading, $html);
            self::assertLessThan(strpos($html, '<table class="items">'), strpos($html, $heading));
            self::assertStringNotContainsString('Document total</div>', $html);
            self::assertSame(1, substr_count($html, 'Grand total'));
            self::assertStringContainsString('<span class="payment-terms-label">Payment Terms:</span> Net 30', $html);
            self::assertStringNotContainsString('Displayed signature images are facsimiles.', $html);
        }
    }

    public function test_unsigned_legacy_images_and_names_are_hidden_and_signed_images_have_fixed_physical_dimensions(): void
    {
        [, $company] = $this->fixture();
        $document = $this->document($company);
        $snapshot = $document->presentation_snapshot;
        $snapshot['signatories'] = [['name' => 'Synthetic Signed Officer', 'title' => 'Director', 'signature_data' => $this->image()]];
        $document->update(['presentation_snapshot' => $snapshot]);
        $unsigned = app(DocumentPresentationService::class)->html($document);
        self::assertStringContainsString('Pending Signature', $unsigned);
        self::assertStringNotContainsString('Synthetic Signed Officer', $unsigned);
        self::assertStringNotContainsString('alt="Authorised signature"', $unsigned);
        $document->signature_confirmation = ['confirmed_at' => '2026-10-24T10:00:00+01:00', 'kind' => 'authorized_signature'];
        $signed = app(DocumentPresentationService::class)->html($document);
        self::assertStringContainsString('Synthetic Signed Officer', $signed);
        self::assertStringContainsString('alt="Authorised signature"', $signed);
        self::assertStringContainsString('width:26.2mm;height:10.6mm', $signed);
        self::assertStringNotContainsString('Displayed signature images are facsimiles.', $signed);
    }

    public function test_templates_stay_visible_and_editing_adds_a_tenant_scoped_audited_revision_that_survives_reload(): void
    {
        [$user, $company] = $this->fixture();
        $base = '/admin/settings/documents';
        $schema = app(DocumentPresentationService::class)->defaults();
        $this->post($base.'/templates', ['name' => 'Synthetic saved template', 'schema' => $schema])->assertSessionHasNoErrors()->assertRedirect();
        $original = DocumentTemplate::where('company_id', $company->id)->firstOrFail();
        $defaults = app(DocumentSettingsService::class)->defaults($company->id);
        $defaults['template_id'] = $original->id;
        app(SettingService::class)->set($company->id, 'documents', 'document_defaults', $defaults);
        $schema['header_mode'] = 'artwork_replace';
        $schema['tin_visible'] = false;
        $schema['vat_visible'] = true;
        $this->put($base.'/templates/'.$original->id, ['name' => 'Synthetic saved template', 'schema' => $schema])->assertSessionHasNoErrors()->assertRedirect();
        $revision = DocumentTemplate::where('company_id', $company->id)->orderByDesc('version')->firstOrFail();
        self::assertSame(2, $revision->version);
        self::assertSame('standard', $original->fresh()->schema['header_mode']);
        self::assertSame('artwork_replace', $revision->schema['header_mode']);
        self::assertSame($revision->id, app(DocumentSettingsService::class)->defaults($company->id)['template_id']);
        $this->get($base.'?section=defaults')->assertOk()->assertInertia(fn (Assert $page) => $page->has('templates', 2)->where('templates.0.schema.tin_visible', false)->where('templates.0.schema.vat_visible', true));
        $foreign = Company::create(['name' => 'Foreign', 'slug' => Str::random(16), 'base_currency' => 'NGN']);
        $other = DocumentTemplate::create(['company_id' => $foreign->id, 'name' => 'Foreign', 'version' => 1, 'schema' => $schema, 'active' => true]);
        $this->put($base.'/templates/'.$other->id, ['name' => 'Forbidden', 'schema' => $schema])->assertNotFound();
        $permission = Permission::where('slug', 'settings.manage')->firstOrFail();
        $user->roles()->wherePivot('company_id', $company->id)->firstOrFail()->permissions()->detach($permission->id);
        $this->put($base.'/templates/'.$original->id, ['name' => 'Forbidden', 'schema' => $schema])->assertForbidden();
        self::assertSame(3, DocumentTemplate::count());
    }

    public function test_a_single_description_taller_than_a_sheet_continues_without_repeating_money_or_losing_text(): void
    {
        [, $company] = $this->fixture();
        $document = $this->document($company);
        $document->lines[0]->description = implode("\n", array_map(fn ($i) => sprintf('DETAIL-%03d Description detail', $i), range(1, 100)));
        $html = app(DocumentPresentationService::class)->html($document, true);
        self::assertStringContainsString('Item continued', $html);
        $pdf = Pdf::loadHTML($html)->setPaper('a4')->output();
        $parsed = (new Parser)->parseContent($pdf);
        self::assertGreaterThan(1, count($parsed->getPages()));
        foreach (range(1, 100) as $i) {
            self::assertSame(1, substr_count($parsed->getText(), sprintf('DETAIL-%03d', $i)));
        }
        $out = getenv('DOCUMENT_CAMPAIGN_PDF_EVIDENCE');
        if ($out) {
            file_put_contents($out.'/single-oversize-description.pdf', $pdf);
        }
    }

    public function test_real_pdf_pagination_ordinary_and_long_rows_preserves_every_item_without_blank_pages(): void
    {
        [, $company] = $this->fixture();
        $out = getenv('DOCUMENT_CAMPAIGN_PDF_EVIDENCE');
        if ($out && ! is_dir($out)) {
            mkdir($out, 0777, true);
        }
        $results = [];
        foreach ([1, 5, 10, 18, 19, 26] as $count) {
            $document = $this->document($company, [], $count);
            $pdf = Pdf::loadHTML(app(DocumentPresentationService::class)->html($document, true))->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultMediaType' => 'print'])->output();
            $parsed = (new Parser)->parseContent($pdf);
            $text = $parsed->getText();
            $pages = count($parsed->getPages());
            if ($out) {
                file_put_contents($out.'/rows-'.$count.'.pdf', $pdf);
            }
            self::assertSame($count <= 18 ? 1 : 2, $pages, 'Unexpected page count for '.$count.' normal rows.');
            foreach (range(1, $count) as $row) {
                self::assertStringContainsString(sprintf('ITEM-%02d', $row), $text);
            }
            foreach ($parsed->getPages() as $page) {
                self::assertNotSame('', trim($page->getText()));
            }
            self::assertSame(1, substr_count($text, 'Grand total'));
            self::assertStringNotContainsString('facsimiles', $text);
            if ($out) {
                file_put_contents($out.'/rows-'.$count.'.pdf', $pdf);
            }
            $results[] = ['scenario' => 'rows-'.$count, 'pages' => $pages, 'rows' => $count];
        }
        $document = $this->document($company, [], 10);
        foreach ($document->lines as $i => $line) {
            $line->description = sprintf('LONG-%02d ', $i + 1).str_repeat("Long description wraps correctly without losing the associated item.\n", $i % 2 ? 5 : 1);
        }
        $pdf = Pdf::loadHTML(app(DocumentPresentationService::class)->html($document, true))->setPaper('a4')->output();
        $parsed = (new Parser)->parseContent($pdf);
        foreach (range(1, 10) as $row) {
            self::assertStringContainsString(sprintf('LONG-%02d', $row), $parsed->getText());
        }
        self::assertGreaterThan(1, count($parsed->getPages()));
        if ($out) {
            file_put_contents($out.'/mixed-long-descriptions.pdf', $pdf);
            $results[] = ['scenario' => 'mixed-long-descriptions', 'pages' => count($parsed->getPages()), 'rows' => 10];
            foreach (['artwork', 'standard', 'tin-only', 'vat-only', 'both-tax-fields', 'no-tax-fields', 'unsigned', 'signed'] as $scenario) {
                $layout = ['header_mode' => $scenario === 'artwork' ? 'artwork_replace' : 'standard', 'tin_visible' => ! in_array($scenario, ['vat-only', 'no-tax-fields']), 'vat_visible' => ! in_array($scenario, ['tin-only', 'no-tax-fields'])];
                $sample = $this->document($company, $layout, 5);
                if ($scenario === 'artwork' || $scenario === 'signed') {
                    $snapshot = $sample->presentation_snapshot;
                    if ($scenario === 'artwork') {
                        $snapshot['letterhead_data'] = $this->image();
                    } else {
                        $snapshot['signatories'] = [['name' => 'Synthetic Signed Officer', 'title' => 'Director', 'signature_data' => $this->image()]];
                        $sample->signature_confirmation = ['confirmed_at' => '2026-10-24T10:00:00+01:00', 'kind' => 'authorized_signature'];
                    }
                    $sample->presentation_snapshot = $snapshot;
                }
                file_put_contents($out.'/'.$scenario.'.pdf', Pdf::loadHTML(app(DocumentPresentationService::class)->html($sample, true))->setPaper('a4')->output());
            }
            foreach ([40 => 'partially-paid', 100 => 'fully-paid'] as $percent => $scenario) {
                $sample = app(DocumentService::class)->post($this->document($company, [], 5), auth()->id());
                $amount = Money::proportion((int) $sample->total_minor, $percent, 100);
                app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'currency' => 'NGN', 'exchange_rate' => '1', 'payment_date' => '2026-10-24', 'cash_account_id' => Account::where('company_id', $company->id)->where('active', true)->where('subtype', 'cash')->value('id'), 'amount_minor' => $amount, 'allocations' => [['document_id' => $sample->id, 'document_amount_minor' => $amount, 'payment_amount_minor' => $amount]]], auth()->id());
                $sample = $sample->fresh('lines');
                $pdf = Pdf::loadHTML(app(DocumentPresentationService::class)->html($sample, true))->setPaper('a4')->output();
                self::assertStringContainsString($percent.'.00% Paid', (new Parser)->parseContent($pdf)->getText());
                file_put_contents($out.'/'.$scenario.'.pdf', $pdf);
            }
            file_put_contents($out.'/generation-results.json', json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
    }
}

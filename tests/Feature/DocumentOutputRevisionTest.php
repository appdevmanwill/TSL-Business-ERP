<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentService;
use App\Services\DocumentSigningService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class DocumentOutputRevisionTest extends TestCase
{
    use RefreshDatabase;

    public static function states(): array
    {
        $cases = [];
        foreach (['quote', 'proforma', 'invoice', 'bill'] as $type) {
            foreach (['draft', 'approved', 'signed'] as $state) {
                $cases[$type.'-'.$state] = [$type, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('states')]
    public function test_output_retains_acceptance_with_status_appropriate_words_and_explicit_signature(string $type, string $state): void
    {
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 11, 3)->startOfDay());
        $actor = User::create(['name' => 'Synthetic Output Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Output Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        $document = app(DocumentService::class)->create($company->id, ['type' => $type, 'issue_date' => '2026-11-03', 'currency' => 'NGN',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Output Buyer'], 'presentation' => ['title' => 'Equipment supply & installation', 'letterhead_align' => 'right',
                'blocks' => [['key' => 'signatories', 'visible' => false, 'align' => 'left']]],
            'lines' => [['description' => 'Quoted service', 'quantity' => '1', 'unit_price_minor' => 10000]]], $actor->id)->fresh('lines');
        if ($state !== 'draft') {
            $document = app(DocumentLifecycleService::class)->approve($document, $actor, $document->draftRevision());
        }
        if ($state === 'signed') {
            $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
            $image = UploadedFile::fake()->image('signature.png', 420, 180);
            Storage::disk('local')->put($path, file_get_contents($image->getRealPath()));
            $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic Output Signer', 'authorized_user_id' => $actor->id, 'active' => true, 'signature_path' => $path]);
            $signing = app(DocumentSigningService::class);
            $review = $signing->review($document, $actor, $signatory->id);
            $document = $signing->sign($document, $actor, $signatory->id, $review['hash']);
        }
        $html = app(DocumentPresentationService::class)->html($document, true);
        self::assertStringContainsString('<div class="document-type">'.DocumentPresentationService::TITLES[$type].'</div>', $html);
        self::assertStringContainsString('<h1>Equipment supply &amp; installation</h1>', $html);
        self::assertStringContainsString('text-align:center;white-space:pre-line', $html);
        self::assertSame(1, substr_count($html, 'Acceptance &amp; authorised signature'));
        self::assertStringContainsString('class="signature-line"', $html);
        self::assertStringContainsString('width:26.2mm;height:10.6mm', $html);
        $pdf = Pdf::loadHTML($html)->setPaper('a4')->setOptions(['defaultMediaType' => 'print'])->output();
        $text = (new Parser)->parseContent($pdf)->getText();
        if ($state === 'draft') {
            self::assertStringContainsString('Pending Signature', $text);
        } else {
            foreach (['Pending Signature', 'Quotation for acceptance', 'No revenue posted by this document', 'DRAFT'] as $phrase) {
                self::assertStringNotContainsString($phrase, $text);
            }
        }
        if ($state === 'signed') {
            self::assertStringContainsString('Synthetic Output Signer', $text);
            self::assertStringContainsString('Signed 03 Nov 2026', $text);
            self::assertStringContainsString('alt="Authorised signature"', $html);
        } else {
            self::assertStringNotContainsString('Synthetic Output Signer', $text);
            self::assertStringNotContainsString('alt="Authorised signature"', $html);
        }
        if ($directory = getenv('DOCUMENT_CAMPAIGN_PDF_EVIDENCE')) {
            if (! is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
            file_put_contents($directory.'/output-'.$type.'-'.$state.'.pdf', $pdf);
        }
    }

    public function test_alignment_and_explicit_blank_or_type_identical_titles_normalize_without_guessing_legacy_intent(): void
    {
        $service = app(DocumentPresentationService::class);
        self::assertSame('center', $service->normalize([], 'quote')['letterhead_align']);
        foreach (['left', 'center', 'right'] as $align) {
            self::assertSame($align, $service->normalize(['letterhead_align' => $align], 'quote')['letterhead_align']);
        }
        foreach ([null, '', '   '] as $title) {
            self::assertSame('', $service->normalize(['title' => $title], 'quote')['title']);
        }
        self::assertSame('Quotation', $service->normalize(['title' => 'Quotation'], 'quote')['title']);
        self::assertSame("Long title\nSecond line", $service->normalize(['title' => "Long title\nSecond line"], 'quote')['title']);
        $this->expectException(ValidationException::class);
        $service->normalize(['letterhead_align' => 'arbitrary-css'], 'quote');
    }
}

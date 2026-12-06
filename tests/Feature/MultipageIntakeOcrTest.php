<?php

namespace Tests\Feature;

use App\Models\IntakeItem;
use App\Models\IntakeSource;
use App\Services\IntakeExtractor;
use App\Services\LocalPdfOcr;
use App\Services\LocalPdfText;
use DomainException;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class MultipageIntakeOcrTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_mixed_pdf_uses_page_two_ocr_for_the_review_candidate_and_creates_no_draft_or_journal(): void
    {
        [$company] = $this->companyFixture();
        Storage::fake('local');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';
        $pdf = new Dompdf;
        $pdf->loadHtml('<div style="page-break-after:always"><pre>Synthetic Field Supplier'."\n".'Invoice: MULTI-02'."\n".'Date: 2026-11-22'."\n"
            .'NGN</pre></div><div><img width="80" height="80" src="data:image/png;base64,'.$png.'"></div>');
        $pdf->render();
        $rendered = $pdf->output();
        $ocr = $this->mock(LocalPdfOcr::class);
        $ocr->shouldReceive('available')->once()->andReturnTrue();
        $ocr->shouldReceive('recognise')->once()->with(Mockery::type('string'), 2, Mockery::type('float'))
            ->andReturn(['text' => "Subtotal: 145.00\nTax: 0.00\nTotal: 145.00", 'method' => 'Synthetic local OCR']);
        $this->post('/intake', ['mode' => 'bill', 'files' => [UploadedFile::fake()->createWithContent('multipage.pdf', $rendered)]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $source = IntakeSource::where('company_id', $company->id)->sole();
        $item = IntakeItem::where('company_id', $company->id)->sole();
        $this->assertSame('MULTI-02', $item->fields['reference']);
        $this->assertSame('145.00', $item->fields['total']);
        $this->assertSame('review', $item->status);
        $this->assertStringContainsString('Local OCR read PDF page(s) 2.', implode(' ', $source->warnings));
        $this->assertStringContainsString('Tax: 0.00', $source->text_preview);
        $this->assertSame(hash('sha256', $rendered), $source->sha256);
        Storage::disk('local')->assertExists($source->path);
        $this->assertDatabaseCount('business_documents', 0);
        $this->assertDatabaseCount('quick_transactions', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_an_unreadable_second_page_is_reported_while_readable_later_pages_are_retained(): void
    {
        $this->mock(LocalPdfText::class)->shouldReceive('extract')->once()->andReturn([
            'text' => '', 'page_texts' => ['', '', ''], 'pages' => 3, 'truncated' => false,
        ]);
        $ocr = $this->mock(LocalPdfOcr::class);
        $ocr->shouldReceive('available')->once()->andReturnTrue();
        $ocr->shouldReceive('recognise')->once()->with('fixture.pdf', 1, Mockery::any())
            ->andReturn(['text' => 'Synthetic Supplier', 'method' => 'Synthetic local OCR']);
        $ocr->shouldReceive('recognise')->once()->with('fixture.pdf', 2, Mockery::any())->andThrow(DomainException::class);
        $ocr->shouldReceive('recognise')->once()->with('fixture.pdf', 3, Mockery::any())
            ->andReturn(['text' => "NGN\nTotal: 275.00", 'method' => 'Synthetic local OCR']);
        $result = app(IntakeExtractor::class)->extract('fixture.pdf', 'pdf');
        $this->assertSame('Synthetic Supplier', $result['items'][0]['vendor']);
        $this->assertSame('275.00', $result['items'][0]['total']);
        $messages = implode(' ', $result['warnings']);
        $this->assertStringContainsString('Local OCR read PDF page(s) 1, 3.', $messages);
        $this->assertStringContainsString('Check PDF page(s) 2 manually', $messages);
    }

    public function test_ocr_attempt_limit_does_not_discard_selectable_text_after_the_last_attempt(): void
    {
        $ocrLimit = LocalPdfOcr::MAX_PAGES;
        $pageTexts = [...array_fill(0, $ocrLimit + 1, ''), "Selectable footer from the last page\nTotal: NGN 35.00"];
        $this->mock(LocalPdfText::class)->shouldReceive('extract')->once()->andReturn([
            'text' => implode("\n", $pageTexts), 'page_texts' => $pageTexts, 'pages' => count($pageTexts), 'truncated' => false,
        ]);
        $ocr = $this->mock(LocalPdfOcr::class);
        $ocr->shouldReceive('available')->once()->andReturnTrue();
        $ocr->shouldReceive('recognise')->times($ocrLimit)->andReturn(['text' => 'Synthetic text', 'method' => 'Mock OCR']);
        $result = app(IntakeExtractor::class)->extract('fixture.pdf', 'pdf');
        $this->assertStringContainsString('Check PDF page(s) '.($ocrLimit + 1).' manually', implode(' ', $result['warnings']));
        $this->assertStringContainsString('Selectable footer from the last page', $result['text']);
        $this->assertSame('35.00', $result['items'][0]['total']);
    }

    public function test_unavailable_ocr_and_exhausted_time_keep_a_candidate_for_manual_review(): void
    {
        $this->mock(LocalPdfText::class)->shouldReceive('extract')->once()->andReturn([
            'text' => '', 'page_texts' => ['', ''], 'pages' => 2, 'truncated' => false,
        ]);
        $ocr = $this->mock(LocalPdfOcr::class);
        $ocr->shouldReceive('available')->twice()->andReturn(false, true);
        $ocr->shouldNotReceive('recognise');
        $extractor = app(IntakeExtractor::class);
        $unsupported = $extractor->extract('fixture.pdf', 'pdf');
        $this->assertSame('Manual review required', $unsupported['method']);
        $this->assertStringContainsString('Check PDF page(s) 1, 2 manually', implode(' ', $unsupported['warnings']));
        $this->assertStringContainsString('PDF OCR is unavailable', implode(' ', $unsupported['warnings']));
        $expired = $extractor->extract('fixture.pdf', 'pdf', hrtime(true) / 1e9 - 1);
        $this->assertSame('Manual review required', $expired['method']);
        $this->assertStringContainsString('OCR reached its file or batch limit', implode(' ', $expired['warnings']));
        $this->assertCount(1, $expired['items']);
    }

    public function test_capture_shares_a_deadline_and_cleans_staged_sources_on_failure(): void
    {
        [$company] = $this->companyFixture();
        Storage::fake('local');
        $existingDepth = DB::transactionLevel();
        $deadlines = [];
        $extractor = $this->partialMock(IntakeExtractor::class);
        $extractor->shouldReceive('extract')->twice()->andReturnUsing(function (string $path, string $extension, float $deadline) use (&$deadlines, $existingDepth) {
            $deadlines[] = $deadline;
            $this->assertSame($existingDepth, DB::transactionLevel());
            if (count($deadlines) === 2) {
                throw new DomainException('Synthetic extraction error.');
            }

            return (new IntakeExtractor)->extract($path, $extension, $deadline);
        });
        $this->postJson('/intake', ['mode' => 'bill', 'files' => [
            UploadedFile::fake()->createWithContent('one.txt', 'First staged file'),
            UploadedFile::fake()->createWithContent('two.txt', 'Second staged file'),
        ]])->assertUnprocessable()->assertJsonPath('message', 'Synthetic extraction error.');
        $this->assertSame($deadlines[0], $deadlines[1]);
        $this->assertSame([], Storage::disk('local')->allFiles('companies/'.$company->id.'/intake'));
        $this->assertDatabaseCount('intake_sources', 0);
        $this->assertDatabaseCount('intake_items', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }
}

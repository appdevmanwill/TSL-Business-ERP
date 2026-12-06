<?php

namespace Tests\Feature;

use App\Models\IntakeItem;
use App\Models\IntakeSource;
use App\Services\LocalOcr;
use App\Services\LocalPdfOcr;
use App\Services\LocalPdfText;
use DomainException;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class BrowserOcrIntakeTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function tinyPngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    }

    private function scannedPdfBytes(): string
    {
        $png = base64_encode($this->tinyPngBytes());
        $pdf = new Dompdf;
        $pdf->loadHtml('<div><img width="120" height="120" src="data:image/png;base64,'.$png.'"></div>');
        $pdf->render();

        return $pdf->output();
    }

    public function test_scanned_pdf_uses_browser_ocr_payload_when_host_ocr_is_unavailable_without_posting(): void
    {
        [$company] = $this->companyFixture();
        Storage::fake('local');
        $rendered = $this->scannedPdfBytes();

        $this->mock(LocalPdfText::class)->shouldReceive('extract')->once()->andReturn([
            'text' => '', 'page_texts' => ['', ''], 'pages' => 2, 'truncated' => false,
        ]);
        $pdfOcr = $this->mock(LocalPdfOcr::class);
        $pdfOcr->shouldReceive('available')->once()->andReturnFalse();
        $pdfOcr->shouldNotReceive('recognise');

        $clientOcr = json_encode([
            '0' => [
                'kind' => 'pdf',
                'text' => "\nACME CLOUD NIGERIA LTD\nInvoice No: INV-OCR-2026-01\nDate: 2026-12-06\nDue Date: 2026-12-20\nCurrency: NGN\nSub-total: NGN 45,000.00\nVAT: NGN 3,375.00\nTotal: NGN 48,375.00",
                'pages_read' => [1],
                'pages_total' => 2,
                'manual_pages' => [2],
                'ocr_used' => true,
            ],
        ]);

        $this->post('/intake', [
            'mode' => 'bill',
            'files' => [UploadedFile::fake()->createWithContent('scanned-invoice.pdf', $rendered)],
            'client_ocr' => $clientOcr,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $source = IntakeSource::where('company_id', $company->id)->sole();
        $item = IntakeItem::where('company_id', $company->id)->sole();

        $this->assertSame('Browser OCR (Tesseract.js) · PDF', $source->method);
        $this->assertSame(hash('sha256', $rendered), $source->sha256);
        Storage::disk('local')->assertExists($source->path);

        $this->assertSame('ACME CLOUD NIGERIA LTD', $item->fields['vendor']);
        $this->assertSame('INV-OCR-2026-01', $item->fields['reference']);
        $this->assertSame('2026-12-06', $item->fields['date']);
        $this->assertSame('2026-12-20', $item->fields['due_date']);
        $this->assertSame('NGN', $item->fields['currency']);
        $this->assertSame('45000.00', $item->fields['subtotal']);
        $this->assertSame('3375.00', $item->fields['tax']);
        $this->assertSame('48375.00', $item->fields['total']);
        $this->assertSame('review', $item->status);

        $warnings = implode(' ', $source->warnings);
        $this->assertStringContainsString('Browser OCR read PDF page(s) 1.', $warnings);
        $this->assertStringContainsString('Check PDF page(s) 2 manually', $warnings);
        $this->assertStringNotContainsString('PDF OCR is unavailable on this host', $warnings);

        $this->assertDatabaseCount('business_documents', 0);
        $this->assertDatabaseCount('quick_transactions', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_receipt_image_uses_browser_ocr_when_host_image_ocr_is_unavailable(): void
    {
        [$company] = $this->companyFixture();
        Storage::fake('local');
        $png = $this->tinyPngBytes();

        $localOcr = $this->mock(LocalOcr::class);
        $localOcr->shouldReceive('recognise')->once()->andThrow(new DomainException('Image OCR is unavailable on this host.'));

        $clientOcr = json_encode([
            '0' => [
                'kind' => 'image',
                'text' => "LAGOS FUEL MART\nReceipt #: RCP-991\nDate: 2026-12-06\nNGN\nSubtotal: 12,500.00\nTax: 0.00\nTotal: 12,500.00",
                'pages_read' => [1],
                'pages_total' => 1,
                'manual_pages' => [],
                'ocr_used' => true,
            ],
        ]);

        $this->post('/intake', [
            'mode' => 'expense',
            'files' => [UploadedFile::fake()->createWithContent('receipt.png', $png)],
            'client_ocr' => $clientOcr,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $source = IntakeSource::where('company_id', $company->id)->sole();
        $item = IntakeItem::where('company_id', $company->id)->sole();

        $this->assertSame('Browser OCR (Tesseract.js)', $source->method);
        $this->assertSame('LAGOS FUEL MART', $item->fields['vendor']);
        $this->assertSame('RCP-991', $item->fields['reference']);
        $this->assertSame('12500.00', $item->fields['total']);
        $this->assertStringContainsString('Browser OCR read this image in your browser.', implode(' ', $source->warnings));
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_mixed_pdf_uses_browser_ocr_when_host_ocr_cannot_read_scanned_second_page(): void
    {
        [$company] = $this->companyFixture();
        Storage::fake('local');
        $rendered = $this->scannedPdfBytes();

        $this->mock(LocalPdfText::class)->shouldReceive('extract')->once()->andReturn([
            'text' => "Mixed Vendor Ltd\nInvoice: MIX-01\nDate: 2026-12-06\nNGN",
            'page_texts' => ["Mixed Vendor Ltd\nInvoice: MIX-01\nDate: 2026-12-06\nNGN", ''],
            'pages' => 2,
            'truncated' => false,
        ]);
        $pdfOcr = $this->mock(LocalPdfOcr::class);
        $pdfOcr->shouldReceive('available')->once()->andReturnFalse();
        $pdfOcr->shouldNotReceive('recognise');

        $clientOcr = json_encode([
            '0' => [
                'kind' => 'pdf',
                'text' => "Mixed Vendor Ltd\nInvoice: MIX-01\nDate: 2026-12-06\nNGN\n\nSubtotal: 800.00\nVAT: 60.00\nTotal: 860.00",
                'pages_read' => [2],
                'pages_total' => 2,
                'manual_pages' => [],
                'ocr_used' => true,
            ],
        ]);

        $this->post('/intake', [
            'mode' => 'bill',
            'files' => [UploadedFile::fake()->createWithContent('mixed.pdf', $rendered)],
            'client_ocr' => $clientOcr,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $source = IntakeSource::where('company_id', $company->id)->sole();
        $item = IntakeItem::where('company_id', $company->id)->sole();

        $this->assertSame('Browser OCR (Tesseract.js) · PDF', $source->method);
        $this->assertSame('MIX-01', $item->fields['reference']);
        $this->assertSame('860.00', $item->fields['total']);
    }

    public function test_invalid_client_ocr_payload_is_rejected_cleanly(): void
    {
        $this->companyFixture();
        Storage::fake('local');

        $this->postJson('/intake', [
            'mode' => 'expense',
            'files' => [UploadedFile::fake()->createWithContent('note.txt', 'hello')],
            'client_ocr' => '{not-valid-json',
        ])->assertUnprocessable()->assertJsonValidationErrors(['client_ocr']);

        $this->postJson('/intake', [
            'mode' => 'expense',
            'files' => [UploadedFile::fake()->createWithContent('note.txt', 'hello')],
            'client_ocr' => json_encode(['bad_key' => ['text' => 'abc']]),
        ])->assertUnprocessable()->assertJsonValidationErrors(['client_ocr']);

        $this->assertDatabaseCount('intake_sources', 0);
    }
}

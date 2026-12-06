<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\IntakeItem;
use App\Models\IntakeSource;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\QuickTransaction;
use App\Models\TaxCode;
use App\Services\IntakeExtractor;
use App\Services\IntakeFingerprint;
use App\Services\IntakeService;
use App\Services\LocalOcr;
use App\Services\LocalProcessEnvironment;
use App\Services\OfficeArchiveGuard;
use DomainException;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class SourceIntakeTest extends TestCase
{
    use CreatesSyntheticCompany,RefreshDatabase;

    private function capture(string $mode = 'bill'): array
    {
        [$c,$a] = $this->companyFixture();
        Storage::fake('local');
        $service = app(IntakeService::class);
        $service->capture($c, $a, [UploadedFile::fake()->createWithContent('receipt.txt', "Synthetic Supplier\nInvoice: SYN-001\nDate: 2026-10-22\nNGN\nSubtotal: 100.00\nTax: 0.00\nTotal: 100.00")], $mode);
        $item = IntakeItem::firstOrFail();
        $f = $item->fields;
        $f['description'] = 'Reviewed office expense';
        $f['tax'] = '0';
        $f['cash_account_id'] = Account::where('company_id', $c->id)->where('subtype', 'cash')->value('id');
        $f['lines'] = [['description' => 'Office service', 'quantity' => '1', 'unit_price' => '100.00']];
        $f['exchange_rate'] = '1';
        $item = $service->save($item, $a, ['revision' => 1, 'included' => true, 'mode' => $mode, 'fields' => $f]);

        return [$c, $a, $item, $service];
    }

    public function test_text_extraction_and_review_create_bill_draft_with_actual_private_evidence_and_no_ledger(): void
    {
        [$c,$a,$i,$s] = $this->capture();
        $this->assertSame('100.00', $i->fields['subtotal']);
        $this->assertSame(0, JournalEntry::count());
        $result = $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
        $bill = BusinessDocument::findOrFail($result->target_id);
        $this->assertSame('draft', $bill->status);
        $this->assertSame('bill', $bill->type);
        $this->assertSame(10000, $bill->total_minor);
        $this->assertSame(1, $bill->attachments()->count());
        $this->assertSame(0, JournalEntry::count());
        $source = IntakeSource::first();
        $this->assertSame($source->sha256, $bill->attachments()->first()->sha256);
        Storage::disk('local')->assertExists($bill->attachments()->first()->path);
        $this->get('/intake')->assertOk()->assertInertia(fn ($page) => $page->component('Intake/Index'));
        $this->get('/intake/sources/'.$source->id)->assertOk()->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, private');
        $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
        $this->assertSame(1, BusinessDocument::count());
    }

    public function test_expense_draft_posts_only_after_separate_explicit_normal_approval_and_cannot_post_twice(): void
    {
        [,$a,$i,$s] = $this->capture('expense');
        $result = $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
        $draft = QuickTransaction::findOrFail($result->target_id);
        $this->assertSame('draft', $draft->status);
        $this->assertSame(0, JournalEntry::count());
        $this->get('/transactions/'.$draft->id)->assertOk();
        $key = (string) Str::uuid();
        $input = ['confirmed' => true, 'expected_revision' => $draft->revision(), 'idempotency_key' => $key];
        $this->post('/transactions/'.$draft->id.'/post', $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/transactions/'.$draft->id.'/post', $input)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame('posted', $draft->fresh()->status);
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_structured_csv_creates_multiple_candidates_without_posting_and_keeps_native_currency_uncertainty(): void
    {
        [$c,$a] = $this->companyFixture();
        Storage::fake('local');
        $csv = "vendor,reference,date,currency,subtotal,tax,total,description\nSupplier A,S-1,2026-10-22,NGN,100,0,100,Item A\nSupplier B,S-2,2026-10-22,USD,20,0,20,Item B\n";
        app(IntakeService::class)->capture($c, $a, [UploadedFile::fake()->createWithContent('rows.csv', $csv)], 'expense');
        $this->assertSame(2, IntakeItem::count());
        $this->assertSame('', IntakeItem::orderByDesc('id')->first()->fields['exchange_rate']);
        $this->assertSame(0, QuickTransaction::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_actual_office_and_text_pdf_formats_extract_candidates_without_executing_formulas(): void
    {
        [$c, $a] = $this->companyFixture();
        Storage::fake('local');
        $directory = sys_get_temp_dir().'/tsl-intake-'.Str::uuid();
        mkdir($directory);
        try {
            $text = "Synthetic Format Supplier\nInvoice: FMT-1\nDate: 2026-10-22\nNGN\nSubtotal: 100.00\nTax: 0.00\nTotal: 100.00";
            $zip = new \ZipArchive;
            $zip->open($directory.'/source.docx', \ZipArchive::CREATE);
            $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.implode('', array_map(fn ($v) => '<w:p><w:r><w:t>'.htmlspecialchars($v).'</w:t></w:r></w:p>', explode("\n", $text))).'</w:body></w:document>');
            $zip->close();
            $docx = app(IntakeExtractor::class)->extract($directory.'/source.docx', 'docx');
            $this->assertSame('100.00', $docx['items'][0]['total']);
            $pdf = new Dompdf;
            $pdf->loadHtml('<pre>'.htmlspecialchars($text).'</pre>');
            $pdf->render();
            file_put_contents($directory.'/source.pdf', $pdf->output());
            $this->assertSame('FMT-1', app(IntakeExtractor::class)->extract($directory.'/source.pdf', 'pdf')['items'][0]['reference']);
            $book = new Spreadsheet;
            $sheet = $book->getActiveSheet();
            $sheet->fromArray([['vendor', 'date', 'currency', 'subtotal', 'total', 'description'], ['Synthetic format', Date::PHPToExcel(new \DateTime('2026-10-22')), 'NGN', 100, '=D2', 'Review formula']]);
            $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            foreach (['Xlsx' => 'xlsx', 'Xls' => 'xls'] as $writer => $extension) {
                $path = $directory.'/source.'.$extension;
                $output = IOFactory::createWriter($book, $writer);
                $output->setPreCalculateFormulas(false);
                $output->save($path);
                $result = app(IntakeExtractor::class)->extract($path, $extension);
                $this->assertSame('2026-10-22', $result['items'][0]['date']);
                $this->assertStringContainsString('Formula values are not executed', implode(' ', $result['warnings']));
                $this->assertStringNotContainsString('=D2', json_encode($result['items']));
            }
            $book->disconnectWorksheets();
            $this->assertSame(0, JournalEntry::count());
        } finally {
            foreach (glob($directory.'/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function test_local_tool_environment_retains_os_context_and_excludes_application_credentials(): void
    {
        putenv('TSL_SYNTHETIC_PROVIDER_SECRET=synthetic-marker');
        $_ENV['TSL_SYNTHETIC_PROVIDER_SECRET'] = 'synthetic-marker';
        try {
            $env = LocalProcessEnvironment::values();
            $this->assertFalse($env['TSL_SYNTHETIC_PROVIDER_SECRET']);
            if (PHP_OS_FAMILY === 'Windows') {
                $this->assertSame(getenv('SystemRoot'), $env['SystemRoot']);
            }
        } finally {
            putenv('TSL_SYNTHETIC_PROVIDER_SECRET');
            unset($_ENV['TSL_SYNTHETIC_PROVIDER_SECRET']);
        }
    }

    public function test_bank_columns_suggest_amount_and_direction_but_keep_reviewed_purpose_and_no_ledger(): void
    {
        [$c, $a] = $this->companyFixture();
        Storage::fake('local');
        $csv = "vendor,transaction_date,currency,debit,credit,narration\nSynthetic Bank,2026-10-22,NGN,,120.50,Incoming customer transfer\nSynthetic Bank,2026-10-22,NGN,40,,Office purchase\n";
        app(IntakeService::class)->capture($c, $a, [UploadedFile::fake()->createWithContent('bank.csv', $csv)], 'expense');
        $items = IntakeItem::orderBy('id')->get();
        $this->assertSame('120.50', $items[0]->fields['subtotal']);
        $this->assertSame('expense', $items[0]->mode);
        $this->assertStringContainsString('suggest income', implode(' ', $items[0]->warnings));
        $this->assertSame('40.00', $items[1]->fields['total']);
        $this->assertSame(0, QuickTransaction::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_duplicate_file_and_supplier_reference_warn_and_require_reason_before_creating_second_draft(): void
    {
        [$c,$a,$i,$s] = $this->capture();
        $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
        $file = UploadedFile::fake()->createWithContent('duplicate.txt', Storage::disk('local')->get($i->source->path));
        $s->capture($c, $a, [$file], 'bill');
        $next = IntakeItem::latest('id')->first();
        $this->assertNotEmpty($next->duplicates);
        $next = $s->save($next, $a, ['revision' => 1, 'included' => true, 'mode' => 'bill', 'fields' => $i->fields]);
        try {
            $s->approve($next, $a, ['revision' => $next->revision, 'confirmed' => true]);
            $this->fail('Duplicate without acknowledgement accepted.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('duplicates', $e->getMessage());
        }
        $s->approve($next, $a, ['revision' => $next->revision, 'confirmed' => true, 'duplicate_confirmed' => true, 'duplicate_reason' => 'Separate legitimate synthetic invoice.']);
        $this->assertSame(2, BusinessDocument::count());
    }

    public function test_excluded_rejected_stale_candidates_and_total_mismatch_never_create_financial_records(): void
    {
        [,$a,$i,$s] = $this->capture();
        $i = $s->save($i, $a, ['revision' => $i->revision, 'included' => false, 'mode' => 'bill', 'fields' => $i->fields]);
        try {
            $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
            $this->fail('Excluded approved.');
        } catch (DomainException) {
            $this->assertSame(0, BusinessDocument::count());
        }
        $f = $i->fields;
        $f['total'] = '900.00';
        $i = $s->save($i, $a, ['revision' => $i->revision, 'included' => true, 'mode' => 'bill', 'fields' => $f]);
        try {
            $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
            $this->fail('Mismatched total approved.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('reconcile', $e->getMessage());
        }
        $s->reject($i, $a, 'Synthetic rejection');
        $this->assertSame('rejected', $i->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, BusinessDocument::count());
    }

    public function test_tax_configuration_change_requires_fresh_review_before_posting_expense_draft(): void
    {
        [$c,$a,$i,$s] = $this->capture('expense');
        $f = $i->fields;
        $f['tax_code_id'] = TaxCode::where('company_id', $c->id)->value('id');
        $f['tax'] = '7.50';
        $f['total'] = '107.50';
        $i = $s->save($i, $a, ['revision' => $i->revision, 'included' => true, 'mode' => 'expense', 'fields' => $f]);
        $r = $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
        TaxCode::where('company_id', $c->id)->update(['rate' => '0.10']);
        $draft = QuickTransaction::findOrFail($r->target_id);
        $this->post('/transactions/'.$draft->id.'/post', ['confirmed' => true, 'expected_revision' => $draft->revision()])->assertSessionHasErrors();
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_other_company_cannot_access_private_source_or_candidate_and_revoked_review_cannot_approve(): void
    {
        [$c,$a,$i] = $this->capture();
        [$other,$user] = $this->companyFixture();
        $this->get('/intake/sources/'.$i->source_id)->assertNotFound();
        $this->post('/intake/'.$i->id.'/approve', ['revision' => $i->revision, 'confirmed' => true])->assertNotFound();
        $this->actingAs($a)->withSession(['company_id' => $c->id, 'password_hash_web' => $a->getAuthPassword()]);
        $permission = Permission::where('slug', 'intake.review')->value('id');
        $a->roles()->first()->permissions()->detach($permission);
        $this->post('/intake/'.$i->id.'/approve', ['revision' => $i->revision, 'confirmed' => true])->assertForbidden();
    }

    public function test_changed_source_bytes_fail_without_creating_draft_or_attachment(): void
    {
        [,$a,$i,$s] = $this->capture();
        Storage::disk('local')->put($i->source->path, 'tampered');
        $this->expectException(DomainException::class);
        $s->approve($i, $a, ['revision' => $i->revision, 'confirmed' => true]);
    }

    public function test_office_archive_rejects_traversal_before_document_parsing(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'intake-office-');
        try {
            $zip = new \ZipArchive;
            $zip->open($path, \ZipArchive::OVERWRITE);
            $zip->addFromString('../word/document.xml', 'unsafe');
            $zip->close();
            $this->expectException(DomainException::class);
            app(OfficeArchiveGuard::class)->inspect($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_image_adapter_retains_uncertainty_without_inventing_confidence(): void
    {
        $this->companyFixture();
        $mock = $this->mock(LocalOcr::class);
        $mock->shouldReceive('recognise')->once()->andReturn(['text' => "Vendor\nNGN\nTotal: 100.00", 'method' => 'Synthetic local OCR', 'confidence' => null]);
        $path = tempnam(sys_get_temp_dir(), 'intake-image-');
        try {
            file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
            $result = app(IntakeExtractor::class)->extract($path, 'png');
            $this->assertSame('100.00', $result['items'][0]['total']);
            $this->assertStringContainsString('unavailable', implode(' ', $result['warnings']));
        } finally {
            @unlink($path);
        }
    }

    public function test_explicit_income_intake_creates_unposted_income_draft_without_expense_misclassification(): void
    {
        [$company,$actor,$item,$service] = $this->capture('income');
        $result = $service->approve($item, $actor, ['revision' => $item->revision, 'confirmed' => true]);
        $draft = QuickTransaction::findOrFail($result->target_id);
        self::assertSame('income', $draft->type);
        self::assertSame('draft', $draft->status);
        self::assertSame('income', $draft->categoryAccount->type);
        self::assertSame(0, JournalEntry::count());
    }

    public function test_normalised_vendor_reference_and_amount_signals_are_indexed_and_updated_on_review(): void
    {
        [$company,$actor,$item,$service] = $this->capture();
        self::assertNotNull($item->identity_sha256);
        self::assertNotNull($item->amount_sha256);
        $fields = $item->fields;
        $fields['reference'] = 'SYN 001';
        $fields['vendor'] = ' SYNTHETIC SUPPLIER ';
        $keys = IntakeFingerprint::keys($fields);
        self::assertSame($item->identity_sha256, $keys['identity_sha256']);
        $fields['reference'] = 'Separate reference';
        $saved = $service->save($item, $actor, ['revision' => $item->revision, 'included' => true, 'mode' => 'bill', 'fields' => $fields]);
        self::assertNotSame($item->identity_sha256, $saved->identity_sha256);
    }
}

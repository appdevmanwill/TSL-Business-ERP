<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreInspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class PortabilityFinancialSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->withoutVite();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 10, 22)->startOfDay());
        $actor = User::create(['name' => 'Synthetic Financial Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Local123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Financial History', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        $this->actingAs($actor)->withSession(['company_id' => $company->id]);
        Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic Tax Identity', 'tax_id' => 'TIN-SYNTHETIC-001']);
        $document = app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Buyer', 'tax_id' => 'TIN-SYNTHETIC-001'],
            'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Synthetic historic service', 'quantity' => '1', 'unit_price_minor' => 10001]]], $actor->id);
        app(DocumentService::class)->post($document, $actor->id);
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'amount_minor' => 3000,
            'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'allocations' => [['document_id' => $document->id, 'document_amount_minor' => 3000, 'payment_amount_minor' => 3000]]], $actor->id);
        $artifact = app(CompanyExport::class)->create($company, $actor, 'company');

        return [$actor, $company, app(PrivateArtifacts::class)->absolute($artifact)];
    }

    /** A forged author can recompute every checksum. Domain validation must still reject the data. */
    private function forged(string $source, string $entity, callable $mutate): UploadedFile
    {
        $zip = new ZipArchive;
        self::assertTrue($zip->open($source) === true);
        $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $contents = [];
        foreach ($manifest['files'] as &$file) {
            $bytes = $zip->getFromName($file['path']);
            if (($file['entity'] ?? '') === $entity) {
                $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_filter(explode("\n", $bytes)));
                $rows[0] = $mutate($rows[0]);
                $bytes = implode("\n", array_map(fn ($row) => json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $rows))."\n";
                $file['bytes'] = strlen($bytes);
                $file['sha256'] = hash('sha256', $bytes);
            }
            $contents[$file['path']] = $bytes;
        }
        unset($file);
        $zip->close();
        $path = Storage::disk('local')->path('forged-'.Str::uuid().'.zip');
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true);
        foreach ($contents as $name => $bytes) {
            $zip->addFromString($name, $bytes);
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $zip->close();

        return new UploadedFile($path, 'forged-history.zip', 'application/zip', null, true);
    }

    public function test_valid_tax_identity_is_business_text_and_not_a_foreign_identifier(): void
    {
        [$actor, $company, $path] = $this->fixture();
        $report = app(RestoreInspection::class)->inspect($company, $actor, new UploadedFile($path, 'valid.zip', 'application/zip', null, true));
        self::assertSame('reviewed', $report->status, json_encode($report->report['errors']));
    }

    public function test_recomputed_hash_does_not_make_unbalanced_posted_history_acceptable(): void
    {
        [$actor, $company, $path] = $this->fixture();
        $upload = $this->forged($path, 'journal_lines', fn ($row) => array_replace($row, ['debit_minor' => $row['debit_minor'] > 0 ? $row['debit_minor'] + 1 : 0]));
        $before = [JournalEntry::count(), Payment::count(), BusinessDocument::count(), DB::table('payment_allocations')->count()];
        $report = app(RestoreInspection::class)->inspect($company, $actor, $upload);
        self::assertSame('blocked', $report->status);
        self::assertStringContainsString('unbalanced', implode(' ', $report->report['errors']));
        self::assertSame($before, [JournalEntry::count(), Payment::count(), BusinessDocument::count(), DB::table('payment_allocations')->count()]);
    }

    public function test_recorded_document_item_totals_are_checked_without_retaining_current_tax_rules(): void
    {
        [$actor, $company, $path] = $this->fixture();
        $upload = $this->forged($path, 'business_document_lines', fn ($row) => array_replace($row, ['subtotal_minor' => 10002, 'total_minor' => 10002]));
        $report = app(RestoreInspection::class)->inspect($company, $actor, $upload);
        self::assertSame('blocked', $report->status);
        self::assertStringContainsString('item totals', implode(' ', $report->report['errors']));
    }

    public function test_recorded_payment_settlement_history_must_exhaust_allocated_amount(): void
    {
        [$actor, $company, $path] = $this->fixture();
        $upload = $this->forged($path, 'payment_allocations', fn ($row) => array_replace($row, ['payment_amount_minor' => 2999]));
        $report = app(RestoreInspection::class)->inspect($company, $actor, $upload);
        self::assertSame('blocked', $report->status);
        self::assertStringContainsString('Payment allocations do not reconcile', implode(' ', $report->report['errors']));
        self::assertSame(0, $report->report['plan']['summary']['journals_posted'] ?? 0);
    }

    public function test_record_limit_fails_cleanly_without_a_partial_ready_artifact(): void
    {
        [$actor, $company] = $this->fixture();
        $before = DB::table('portability_artifacts')->count();
        config(['portability.max_records' => 2]);
        try {
            app(CompanyExport::class)->create($company, $actor, 'company');
            self::fail('Oversized export accepted.');
        } catch (\DomainException $failure) {
            self::assertStringContainsString('too large', $failure->getMessage());
        }
        self::assertSame($before, DB::table('portability_artifacts')->count());
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'portability.export.failed']);
    }

    public function test_expired_orphan_workspaces_are_cleaned_without_following_arbitrary_paths(): void
    {
        [$actor, $company] = $this->fixture();
        $id = (string) Str::uuid();
        $path = 'companies/'.$company->id.'/portability/'.$id.'/package.zip';
        Storage::disk('local')->put($path, 'Synthetic interrupted export');
        touch(Storage::disk('local')->path($path), now()->subHours(config('portability.retention_hours') + 1)->timestamp);
        $unrelated = 'companies/'.$company->id.'/portability/'.$id.'/retained-owner-file.txt';
        Storage::disk('local')->put($unrelated, 'Must remain');
        app(PrivateArtifacts::class)->expire($company->id);
        self::assertFalse(Storage::disk('local')->exists($path));
        self::assertTrue(Storage::disk('local')->exists($unrelated));
    }
}

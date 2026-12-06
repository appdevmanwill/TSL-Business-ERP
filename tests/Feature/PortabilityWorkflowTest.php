<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PortabilityArtifact;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\RestoreInspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortabilityWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 10, 22)->startOfDay());
    }

    private function fixture(): array
    {
        $actor = User::create(['name' => 'Synthetic Portability Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Local123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Portable Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        $this->actingAs($actor)->withSession(['company_id' => $company->id]);

        return [$actor, $company];
    }

    private function invoice(Company $company, User $actor): BusinessDocument
    {
        $document = app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'issue_date' => '2026-10-22', 'due_date' => '2026-11-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Customer'], 'lines' => [['description' => 'Synthetic service', 'quantity' => '1', 'unit_price_minor' => 10001]]], $actor->id);

        return app(DocumentService::class)->post($document, $actor->id);
    }

    public function test_company_export_passes_its_own_untrusted_parser_and_preserves_financial_records(): void
    {
        [$actor, $company] = $this->fixture();
        $document = $this->invoice($company, $actor);
        $baseline = [BusinessDocument::count(), JournalEntry::count(), Payment::count(), DB::table('journal_lines')->sum('debit_minor')];
        $artifact = app(CompanyExport::class)->create($company, $actor, 'company');
        $verified = app(PackageInspector::class)->inspect(Storage::disk('local')->path($artifact->path));
        self::assertSame('tsl-business-portability', $verified['manifest']['format']);
        self::assertSame(1, $verified['counts']['business_documents']);
        self::assertSame(1, $verified['counts']['journal_entries']);
        self::assertSame($baseline, [BusinessDocument::count(), JournalEntry::count(), Payment::count(), DB::table('journal_lines')->sum('debit_minor')]);
        self::assertSame('posted', $document->fresh()->status);
        $this->get('/admin/settings/portability')->assertOk();
        $download = $this->get('/admin/settings/portability/exports/'.$artifact->id.'/download')->assertOk();
        self::assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
    }

    public function test_scoped_export_contains_payment_dependencies_and_inspection_posts_nothing(): void
    {
        [$actor, $company] = $this->fixture();
        $document = $this->invoice($company, $actor);
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'), 'amount_minor' => 3000,
            'allocations' => [['document_id' => $document->id, 'document_amount_minor' => 3000, 'payment_amount_minor' => 3000]]], $actor->id);
        $export = app(CompanyExport::class)->create($company, $actor, 'own');
        self::assertSame(1, $export->summary['counts']['payment_allocations']);
        $path = Storage::disk('local')->path($export->path);
        $baseline = [BusinessDocument::count(), JournalEntry::count(), Payment::count(), DB::table('payment_allocations')->count()];
        $inspection = app(RestoreInspection::class)->inspect($company, $actor, new UploadedFile($path, 'business.zip', 'application/zip', null, true));
        self::assertSame('reviewed', $inspection->status, json_encode($inspection->report['errors']));
        self::assertFalse($inspection->report['execution_available']);
        self::assertSame($baseline, [BusinessDocument::count(), JournalEntry::count(), Payment::count(), DB::table('payment_allocations')->count()]);
        $this->get('/admin/settings/portability/inspections/'.$inspection->id)->assertOk();
        $this->get('/admin/settings/portability/inspections/'.$inspection->id.'/report.json')->assertOk();
    }

    public function test_plan_is_inspection_only_repeatable_and_detects_material_changes_with_same_timestamp(): void
    {
        [$actor, $company] = $this->fixture();
        $document = $this->invoice($company, $actor);
        $export = app(CompanyExport::class)->create($company, $actor, 'company');
        $inspection = app(RestoreInspection::class)->inspect($company, $actor, new UploadedFile(Storage::disk('local')->path($export->path), 'business.zip', 'application/zip', null, true));
        self::assertSame('reviewed', $inspection->status, json_encode($inspection->report['errors']));
        $choices = array_fill_keys(array_column($inspection->report['candidates'], 'source_ref'), 'skip');
        $service = app(RestoreInspection::class);
        $service->savePlan($company, $actor, $inspection, $choices, true);
        $inspection->refresh();
        self::assertSame(0, $inspection->report['plan']['summary']['created']);
        self::assertSame(0, $inspection->report['plan']['summary']['journals_posted']);
        $service->checkPlan($company, $actor, $inspection, $inspection->report['plan']['fingerprint']);
        DB::table('business_documents')->where('id', $document->id)->update(['reference' => 'Synthetic concurrent change']);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('target company or package changed');
        $service->checkPlan($company, $actor, $inspection, $inspection->report['plan']['fingerprint']);
    }

    public function test_malformed_archive_has_a_durable_blocked_report_without_business_mutation(): void
    {
        [$actor, $company] = $this->fixture();
        $upload = UploadedFile::fake()->createWithContent('invalid.zip', 'not a zip archive');
        $artifact = app(RestoreInspection::class)->inspect($company, $actor, $upload);
        self::assertSame('blocked', $artifact->status);
        self::assertNotEmpty($artifact->report['errors']);
        self::assertSame(0, JournalEntry::count());
        self::assertSame(0, BusinessDocument::count());
        self::assertSame(1, PortabilityArtifact::count());
    }
}

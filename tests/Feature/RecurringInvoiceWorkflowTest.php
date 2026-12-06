<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRate;
use App\Models\InvoiceSchedule;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class RecurringInvoiceWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_one_reviewed_occurrence_generates_an_unsigned_draft_and_requires_normal_independent_approval_and_posting(): void
    {
        [$company, $owner, $reviewer, $source] = $this->fixture();
        $this->get('/documents/view/'.$source->id)->assertInertia(fn (Assert $page) => $page
            ->where('recurring.href', '/recurring-invoices?source='.$source->id));
        $this->get('/recurring-invoices?source='.$source->id)->assertInertia(fn (Assert $page) => $page
            ->where('sources.0.id', $source->id));
        $schedule = $this->submit($source);
        $path = '/recurring-invoices/'.$schedule->id;
        $this->get($path)->assertInertia(fn (Assert $page) => $page
            ->where('schedule.starts_on', '2026-01-31')->where('schedule.next_on', '2026-01-31'));

        $this->artisan('tsl:recurring-invoices')->assertSuccessful();
        $this->assertDatabaseCount('invoice_occurrences', 0);
        $this->postJson($path.'/decide', ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->assignAccount($company, $reviewer);
        $this->post($path.'/decide', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/generate', ['scheduled_on' => '2026-01-31', 'confirmed' => true])->assertForbidden();
        $this->assignAccount($company, $owner);
        $this->postJson('/recurring-invoices', $this->proposal($source))->assertUnprocessable();
        $this->postJson($path.'/generate', ['scheduled_on' => '2026-01-31', 'confirmed' => true])->assertUnprocessable();

        $this->setDate('2026-01-30 23:15:00 UTC'); // The company books are already on January 31.
        $this->artisan('tsl:recurring-invoices', ['--company' => $company->id])->expectsOutput('Recurring invoice drafts generated: 1. Schedules requiring review: 0.')->assertSuccessful();
        $draft = BusinessDocument::where('status', 'draft')->sole();
        $this->assertSame('2026-01-31', $draft->issue_date->toDateString());
        $this->assertSame('2026-02-10', $draft->due_date->toDateString());
        $this->assertSame($source->contact_id, $draft->contact_id);
        $this->assertSame($owner->id, $draft->created_by);
        $this->assertSame(10750, (int) $draft->total_minor);
        $this->assertNull($draft->signature_confirmation);
        $this->assertArrayNotHasKey('approval', $draft->metadata);
        $this->assertTrue($draft->metadata['recurring_invoice']);
        $this->assertSame('2026-02-28', $schedule->fresh()->next_on->toDateString());
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->artisan('tsl:recurring-invoices')->expectsOutput('Recurring invoice drafts generated: 0. Schedules requiring review: 0.')->assertSuccessful();
        $this->postJson($path.'/generate', ['scheduled_on' => '2026-01-31', 'confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('invoice_occurrences', 1);
        $this->get($path)->assertInertia(fn (Assert $page) => $page
            ->where('schedule.next_on', '2026-02-28')->where('history.data.0.scheduled_on', '2026-01-31'));
        $document = '/documents/view/'.$draft->id;
        $this->get($document)->assertInertia(fn (Assert $page) => $page->where('recurring.href', $path)->where('approvalAccess.can_approve', false));
        $this->postJson($document.'/post', $this->approval($draft))->assertUnprocessable();
        $this->postJson($document.'/approve', $this->approval($draft))->assertForbidden();
        $this->assignAccount($company, $reviewer);
        $this->post($document.'/approve', $this->approval($draft))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 1);
        $this->post($document.'/post', $this->approval($draft->fresh()))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->signature_confirmation);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertSame('posted', $source->fresh()->status);

        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $archive = app(PrivateArtifacts::class)->absolute($artifact);
        $inspection = app(PackageInspector::class)->inspect($archive);
        $this->assertSame(1, $inspection['manifest']['counts']['invoice_schedules']);
        $this->assertSame(1, $inspection['manifest']['counts']['invoice_occurrences']);
        $this->companyFixture();
        $this->get($path)->assertNotFound();
    }

    public function test_pause_skip_resume_and_replacement_preserve_date_anchors_and_occurrence_history(): void
    {
        [$company, $owner, $reviewer, $source] = $this->fixture();
        $schedule = $this->submit($source, ['ends_on' => '2026-03-31']);
        $path = '/recurring-invoices/'.$schedule->id;
        $this->decide($company, $reviewer, $path, 'approve');
        $this->setDate('2026-01-31 12:00:00 Africa/Lagos');
        $this->assignAccount($company, $owner);
        $this->post($path.'/generate', ['scheduled_on' => '2026-01-31', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->decide($company, $reviewer, $path, 'pause');
        $this->setDate('2026-02-28 12:00:00 Africa/Lagos');
        $this->artisan('tsl:recurring-invoices')->assertSuccessful();
        $this->assertDatabaseCount('invoice_occurrences', 1);
        $this->post($path.'/skip', ['scheduled_on' => '2026-02-28', 'note' => 'Service waived for this month', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-03-31', $schedule->fresh()->next_on->toDateString());
        $this->decide($company, $reviewer, $path, 'resume');
        $this->setDate('2026-04-02 10:00:00 Africa/Lagos');
        $this->artisan('tsl:recurring-invoices')->assertSuccessful();
        $this->assertSame('completed', $schedule->fresh()->status);
        $this->assertNull($schedule->fresh()->next_on);
        $this->assertDatabaseCount('invoice_occurrences', 3);
        $this->assertDatabaseHas('invoice_occurrences', ['scheduled_on' => '2026-02-28', 'kind' => 'skipped', 'business_document_id' => null]);
        $last = $schedule->occurrences()->where('scheduled_on', '2026-03-31')->sole()->document;
        $this->assertSame('2026-04-02', $last->issue_date->toDateString());
        $this->assertSame('2026-04-12', $last->due_date->toDateString());
        $this->assertDatabaseCount('journal_entries', 1);
        $this->setDate('2026-03-31 13:00:00 Africa/Lagos');
        $this->assignAccount($company, $owner);
        $this->postJson('/recurring-invoices', ['starts_on' => '2026-03-31'] + $this->proposal($source))->assertUnprocessable();
        $new = $this->submit($source, ['starts_on' => '2026-04-30', 'month_end' => true, 'interval_months' => 3]);
        $this->assertNotSame($schedule->id, $new->id);
    }

    public function test_changed_source_and_revoked_preparer_hold_the_schedule_without_creating_any_drafts(): void
    {
        [$company, $owner, $reviewer, $source] = $this->fixture();
        $schedule = $this->submit($source);
        $path = '/recurring-invoices/'.$schedule->id;
        $this->decide($company, $reviewer, $path, 'approve');
        $this->setDate('2026-01-31 12:00:00 Africa/Lagos');
        $source->contact->update(['type' => 'supplier']);
        $this->artisan('tsl:recurring-invoices')->expectsOutput('Recurring invoice drafts generated: 0. Schedules requiring review: 1.')->assertExitCode(1);
        $this->assertStringContainsString('original invoice linked to a customer', $schedule->fresh()->last_error);
        $this->assertSame('2026-01-31', $schedule->fresh()->next_on->toDateString());
        $this->artisan('tsl:recurring-invoices')->assertSuccessful();
        $source->contact->update(['type' => 'customer']);
        $source->lines()->firstOrFail()->update(['description' => 'Terms changed after review']);
        $this->assignAccount($company, $owner);
        $this->postJson($path.'/generate', ['scheduled_on' => '2026-01-31', 'confirmed' => true])->assertUnprocessable();
        $this->assertStringContainsString('original invoice terms changed', $schedule->fresh()->last_error);
        $this->setDate('2026-02-01 12:00:00 Africa/Lagos');
        $company->users()->updateExistingPivot($owner->id, ['status' => 'inactive']);
        $this->artisan('tsl:recurring-invoices')->assertExitCode(1);
        $this->assertStringContainsString('preparer no longer has access', $schedule->fresh()->last_error);
        $this->assertDatabaseCount('invoice_occurrences', 0);
        $this->assertDatabaseCount('business_documents', 1);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_foreign_currency_occurrence_waits_for_an_effective_rate_and_uses_it_on_retry(): void
    {
        [$company, $owner, $reviewer, $source] = $this->fixture('USD');
        $schedule = $this->submit($source);
        $path = '/recurring-invoices/'.$schedule->id;
        $this->decide($company, $reviewer, $path, 'approve');
        $this->setDate('2026-01-31 12:00:00 Africa/Lagos');
        CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD',
            'rate' => '1500', 'effective_date' => '2026-02-01', 'active' => true]);
        $this->artisan('tsl:recurring-invoices')->assertExitCode(1);
        $this->assertStringContainsString('configure an exchange rate effective', $schedule->fresh()->last_error);
        $this->assertDatabaseCount('invoice_occurrences', 0);
        CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD',
            'rate' => '1400', 'effective_date' => '2026-01-31', 'active' => true]);
        $this->assignAccount($company, $owner);
        $this->post($path.'/generate', ['scheduled_on' => '2026-01-31', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $draft = $schedule->occurrences()->sole()->document;
        $this->assertSame('USD', $draft->currency);
        $this->assertSame('1400.00000000', $draft->exchange_rate);
        $this->assertSame('1200.00000000', $source->fresh()->exchange_rate);
        $this->assertSame($source->total_minor, $draft->total_minor);
        $this->assertNull($schedule->fresh()->last_error);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_run_rate_normalizes_reviewed_net_prices_in_each_currency_and_excludes_ineligible_schedules(): void
    {
        [$company, $owner, $reviewer, $source] = $this->fixture();
        $monthly = $this->submit($source, ['ends_on' => '2026-02-28']);
        $sourceInvoice = function (int $minor, string $currency = 'NGN') use ($company, $owner, $source) {
            $documents = app(DocumentService::class);

            return $documents->post($documents->create($company->id, [
                'type' => 'invoice', 'issue_date' => '2026-01-05', 'contact_id' => $source->contact_id, 'contact_mode' => 'existing',
                'currency' => $currency, 'exchange_rate' => $currency === 'NGN' ? '1' : '1200',
                'lines' => [['description' => 'Synthetic recurring terms', 'quantity' => '1', 'unit_price_minor' => $minor]],
            ], $owner->id), $owner->id);
        };
        $quarter = $this->submit($sourceInvoice(10000, 'USD'), ['reference' => 'QA-QUARTER', 'interval_months' => 3]);
        $annual = $this->submit($sourceInvoice(12007), ['reference' => 'QA-ANNUAL', 'interval_months' => 12]);
        $paused = $this->submit($sourceInvoice(20000), ['reference' => 'QA-PAUSED']);
        $upcoming = $this->submit($sourceInvoice(30000), ['reference' => 'QA-UPCOMING', 'starts_on' => '2026-04-01']);
        $staleSource = $sourceInvoice(50000);
        $stale = $this->submit($staleSource, ['reference' => 'QA-STALE']);
        $this->submit($sourceInvoice(65000), ['reference' => 'QA-PENDING']);
        foreach ([$monthly, $quarter, $annual, $paused, $upcoming, $stale] as $schedule) {
            $this->decide($company, $reviewer, '/recurring-invoices/'.$schedule->id, 'approve');
        }
        $this->decide($company, $reviewer, '/recurring-invoices/'.$paused->id, 'pause');
        $staleSource->update(['subtotal_minor' => 50001]);
        $this->assignAccount($company, $owner);
        $this->setDate('2026-01-31 10:00:00 Africa/Lagos');
        $path = '/reports/contract-revenue';
        $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/ContractRevenue')->where('view', 'recurring')->where('today', '2026-01-31')
            ->where('report.totals.0.currency', 'NGN')->where('report.totals.0.arr_minor', 132007)
            ->where('report.totals.0.mrr_minor', 11001)->where('report.totals.0.schedule_count', 2)
            ->where('report.totals.1.currency', 'USD')->where('report.totals.1.arr_minor', 40000)->where('report.totals.1.mrr_minor', 3333)
            ->where('rows.total', 6)->where('rows.data.0.net_minor', 10000)
            ->where('rows.data.3.status', 'paused')->where('rows.data.4.status', 'upcoming')
            ->where('rows.data.5.status', 'review')->where('rows.data.5.net_minor', null));
        $this->setDate('2026-03-01 10:00:00 Africa/Lagos');
        $this->get($path.'?as_of=2026-01-29')->assertInertia(fn (Assert $page) => $page
            ->where('today', '2026-03-01')->where('rows.data.0.status', 'term_ended')->where('report.totals.0.arr_minor', 12007));
        $this->assertDatabaseCount('invoice_occurrences', 0);
        $this->assertDatabaseCount('journal_entries', 7);

        $this->assignAccount($company, $reviewer);
        $this->get($path)->assertForbidden();
        $roleService = app(RoleManagementService::class);
        $role = $roleService->save($company, $owner, ['name' => 'Report and billing reader', 'slug' => 'billing_report_reader',
            'permissions' => ['reports.view', 'billing.view'], 'confirmed' => true]);
        $roleService->assign($company, $owner, $reviewer, [$role->id]);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('allowed.deferred', false));
        $this->get($path.'?view=deferred')->assertForbidden();

        $this->companyFixture();
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('rows.total', 0)->has('report.totals', 0));
    }

    private function fixture(string $currency = 'NGN'): array
    {
        $this->setDate('2026-01-30 12:00:00 Africa/Lagos');
        [$company, $owner] = $this->companyFixture();
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Recurring invoice reviewer', 'slug' => 'invoice_review',
            'permissions' => ['billing.view', 'billing.review', 'documents.view', 'documents.approve', 'documents.post'], 'confirmed' => true]);
        $reviewer = User::create(['name' => 'Synthetic schedule reviewer', 'username' => Str::random(13), 'email' => Str::random(13).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        $customer = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic SLA customer', 'payment_terms_days' => 10]);
        $documents = app(DocumentService::class);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $draft = $documents->create($company->id, ['type' => 'invoice', 'contact_id' => $customer->id, 'contact_mode' => 'existing',
            'issue_date' => '2026-01-04', 'currency' => $currency, 'exchange_rate' => $currency === 'NGN' ? '1' : '1200', 'lines' => [
                ['description' => 'Managed support', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => $tax->id],
            ]], $owner->id);

        return [$company, $owner, $reviewer, $documents->post($draft, $owner->id)];
    }

    private function submit(BusinessDocument $source, array $override = []): InvoiceSchedule
    {
        $this->post('/recurring-invoices', $override + $this->proposal($source))->assertRedirect()->assertSessionHasNoErrors();

        return InvoiceSchedule::latest('id')->firstOrFail();
    }

    private function proposal(BusinessDocument $source): array
    {
        return ['source_document_id' => $source->id, 'reference' => 'QA-SLA-MONTHLY', 'starts_on' => '2026-01-31',
            'interval_months' => 1, 'due_days' => 10, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function decide(Company $company, User $reviewer, string $path, string $action): void
    {
        $this->assignAccount($company, $reviewer);
        $this->post($path.'/decide', ['decision' => $action, 'confirmed' => true, 'note' => 'Reviewed agreement and service dates'])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function approval(BusinessDocument $document): array
    {
        return ['expected_revision' => $document->draftRevision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function assignAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function setDate(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date));
    }
}

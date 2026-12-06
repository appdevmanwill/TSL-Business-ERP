<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRate;
use App\Models\PortabilityArtifact;
use App\Models\User;
use App\Models\Webhook;
use App\Services\AttachmentService;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PortableSchema;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreInspection;
use App\Services\SettingService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/** End-to-end portability proof uses synthetic in-memory business data and fake private storage. */
class CompanyPortabilityTest extends TestCase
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
        $user = $this->user('Synthetic Portability Owner');
        $company = Company::create(['name' => 'Synthetic Portability Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic Dependency Buyer', 'email' => 'buyer@example.test']);

        return [$user, $company, $contact];
    }

    private function user(string $name = 'Synthetic Portability User'): User
    {
        return User::create(['name' => $name, 'display_name' => 'Synthetic Actor', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'synthetic-local-only-password', 'status' => 'active']);
    }

    private function document(Company $company, User $user, ?Contact $contact = null, array $override = [])
    {
        return app(DocumentService::class)->create($company->id, $override + ['type' => 'invoice', 'contact_mode' => 'existing', 'contact_id' => $contact?->id,
            'issue_date' => '2026-10-22', 'due_date' => '2026-11-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['description' => 'Synthetic export service', 'quantity' => '1', 'unit_price_minor' => 10000]]], $user->id);
    }

    private function package(PortabilityArtifact $artifact): array
    {
        $archive = new ZipArchive;
        self::assertTrue($archive->open(app(PrivateArtifacts::class)->absolute($artifact)) === true);
        try {
            $manifest = json_decode($archive->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $records = $contents = [];
            foreach ($manifest['files'] as $file) {
                $bytes = $archive->getFromName($file['path']);
                self::assertIsString($bytes);
                self::assertSame($file['bytes'], strlen($bytes));
                self::assertSame($file['sha256'], hash('sha256', $bytes));
                $contents[$file['path']] = $bytes;
                if ($file['kind'] !== 'records') {
                    continue;
                }
                $records[$file['entity']] = array_values(array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                    array_filter(explode("\n", $bytes), fn ($line) => $line !== '')));
                self::assertSame($manifest['counts'][$file['entity']], count($records[$file['entity']]));
            }

            return compact('manifest', 'records', 'contents');
        } finally {
            $archive->close();
        }
    }

    private function inspect(Company $company, User $user, PortabilityArtifact $export): PortabilityArtifact
    {
        return app(RestoreInspection::class)->inspect($company, $user, UploadedFile::fake()->createWithContent('synthetic-company.zip',
            file_get_contents(app(PrivateArtifacts::class)->absolute($export))));
    }

    private function businessState(): string
    {
        $snapshot = [];
        foreach (array_keys(PortableSchema::entities()) as $table) {
            if ($table === 'actors' || $table === 'audit_events') {
                continue;
            }
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function allowOnly(User $user, Company $company, array $slugs): void
    {
        $role = $user->roles()->wherePivot('company_id', $company->id)->firstOrFail();
        $role->permissions()->sync(DB::table('permissions')->whereIn('slug', $slugs)->pluck('id'));
    }

    public function test_company_export_manifest_checksums_counts_and_secret_exclusions_are_enforced_in_application(): void
    {
        [$owner, $company, $contact] = $this->fixture();
        $document = $this->document($company, $owner, $contact);
        app(DocumentService::class)->post($document, $owner->id);
        $settings = app(SettingService::class);
        $settings->set($company->id, 'general', 'default_theme', 'dark');
        $settings->set($company->id, 'mail', 'smtp_password', 'SYNTHETIC_SMTP_SECRET_MARKER', true);
        $settings->set($company->id, 'mail', 'smtp_host', 'SYNTHETIC_SMTP_HOST_MARKER');
        $settings->set(null, 'auth', 'registration_enabled', 'SYNTHETIC_GLOBAL_MARKER');
        ApiKey::create(['company_id' => $company->id, 'name' => 'SYNTHETIC_API_MARKER', 'prefix' => 'synthetic', 'token_hash' => str_repeat('a', 64)]);
        Webhook::create(['company_id' => $company->id, 'name' => 'Synthetic hook', 'url' => 'https://example.test/hook', 'secret' => 'SYNTHETIC_WEBHOOK_SECRET_MARKER', 'events' => []]);
        DB::table('audit_events')->insert(['company_id' => $company->id, 'user_id' => $owner->id, 'event' => 'synthetic.test',
            'before' => json_encode(['password' => 'SYNTHETIC_AUDIT_SECRET_MARKER']), 'ip_address' => '203.0.113.99', 'user_agent' => 'SYNTHETIC_USER_AGENT_MARKER', 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->businessState();
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        self::assertSame($before, $this->businessState());
        $package = $this->package($artifact);
        self::assertSame('tsl-business-portability', $package['manifest']['format']);
        self::assertSame(2, $package['manifest']['schema_version']);
        self::assertSame(1, $package['manifest']['counts']['business_documents']);
        self::assertSame(1, $package['manifest']['counts']['journal_entries']);
        self::assertNotEmpty($package['manifest']['excluded_sections']);
        $text = implode("\n", $package['contents']);
        foreach (['SYNTHETIC_SMTP_SECRET_MARKER', 'SYNTHETIC_SMTP_HOST_MARKER', 'SYNTHETIC_GLOBAL_MARKER', 'SYNTHETIC_API_MARKER', 'SYNTHETIC_WEBHOOK_SECRET_MARKER',
            'SYNTHETIC_AUDIT_SECRET_MARKER', 'SYNTHETIC_USER_AGENT_MARKER', '203.0.113.99', $owner->getRawOriginal('password')] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertSame([['id' => 'actors:'.$owner->id, 'name' => $owner->name, 'display_name' => $owner->display_name]],
            array_map(fn ($row) => ['id' => $row['ref'], 'name' => $row['name'], 'display_name' => $row['display_name']], $package['records']['actors']));
        self::assertSame(['default_theme'], array_column($package['records']['settings'], 'key'));
        self::assertDatabaseHas('audit_events', ['company_id' => $company->id, 'user_id' => $owner->id, 'event' => 'portability.export.created']);
        self::assertSame('ready', $artifact->status);
        self::assertStringStartsWith('companies/'.$company->id.'/portability/', $artifact->path);
        self::assertSame(hash_file('sha256', app(PrivateArtifacts::class)->absolute($artifact)), $artifact->sha256);
    }

    public function test_own_and_admin_user_exports_include_dependencies_without_other_user_documents_or_other_tenants(): void
    {
        [$owner, $company, $contact] = $this->fixture();
        $other = $this->user('Synthetic Other Creator');
        $company->users()->attach($other->id, ['status' => 'active']);
        $owned = $this->document($company, $owner, $contact);
        $this->document($company, $other, $contact, ['reference' => 'OTHER_CREATOR_RECORD']);
        $foreign = Company::create(['name' => 'FOREIGN_COMPANY_MARKER', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign, $owner);
        $this->document($foreign, $owner, null, ['reference' => 'FOREIGN_DOCUMENT_MARKER']);
        $package = $this->package(app(CompanyExport::class)->create($company, $owner, 'own'));
        self::assertSame(['business_documents:'.$owned->id], array_column($package['records']['business_documents'], 'ref'));
        self::assertSame(['contacts:'.$contact->id], array_column($package['records']['contacts'], 'ref'));
        self::assertStringNotContainsString('FOREIGN_COMPANY_MARKER', implode('', $package['contents']));
        self::assertStringNotContainsString('OTHER_CREATOR_RECORD', implode('', $package['contents']));
        $otherPackage = $this->package(app(CompanyExport::class)->create($company, $owner, 'user', $other->id));
        self::assertSame(1, count($otherPackage['records']['business_documents']));
        self::assertSame('OTHER_CREATOR_RECORD', $otherPackage['records']['business_documents'][0]['reference']);
        $this->allowOnly($owner, $company, ['portability.export_own', 'documents.view']);
        $this->postJson('/admin/settings/portability/exports', ['scope' => 'company'])->assertForbidden();
        $this->postJson('/admin/settings/portability/exports', ['scope' => 'user', 'user_id' => $other->id])->assertForbidden();
        $own = app(CompanyExport::class)->create($company, $owner, 'own', $other->id);
        self::assertSame($owner->id, $own->subject_user_id);
    }

    public function test_attachment_bytes_and_ownership_are_verified_and_missing_or_foreign_paths_stop_export(): void
    {
        [$owner, $company, $contact] = $this->fixture();
        $document = $this->document($company, $owner, $contact);
        $attachment = app(AttachmentService::class)->store($company->id, $document, UploadedFile::fake()->createWithContent('synthetic.txt', 'Synthetic private evidence bytes'), $owner->id);
        $package = $this->package(app(CompanyExport::class)->create($company, $owner, 'company'));
        $files = array_values(array_filter($package['manifest']['files'], fn ($file) => $file['kind'] === 'attachment'));
        self::assertCount(1, $files);
        self::assertSame('Synthetic private evidence bytes', $package['contents'][$files[0]['path']]);
        self::assertSame('attachments:'.$attachment->id, $files[0]['record_ref']);
        self::assertArrayNotHasKey('path', $package['records']['attachments'][0]);
        $original = $attachment->path;
        foreach (['companies/999/attachments/foreign.txt', 'companies/'.$company->id.'/attachments/missing.txt', 'companies/'.$company->id.'/attachments/../../.env'] as $path) {
            $attachment->update(['path' => $path]);
            try {
                app(CompanyExport::class)->create($company, $owner, 'company');
                self::fail('Unsafe/missing attachment exported.');
            } catch (DomainException $failure) {
                self::assertNotSame('', $failure->getMessage());
            }
        }
        $attachment->update(['path' => $original]);
        Storage::disk('local')->put($original, 'tampered bytes');
        try {
            app(CompanyExport::class)->create($company, $owner, 'company');
            self::fail('Tampered attachment exported.');
        } catch (DomainException $failure) {
            self::assertStringContainsString('checksum', $failure->getMessage());
        }
        self::assertSame(1, PortabilityArtifact::where('kind', 'export')->count());
    }

    public function test_historical_tax_rate_customer_and_snapshot_survive_export_and_inspection_without_mutation(): void
    {
        [$owner, $company, $contact] = $this->fixture();
        $tax = DB::table('tax_codes')->where('company_id', $company->id)->first();
        $document = $this->document($company, $owner, $contact, ['currency' => 'USD', 'exchange_rate' => '1500.12345678',
            'lines' => [['description' => 'Historical synthetic tax line', 'quantity' => '3', 'unit_price_minor' => 13, 'tax_code_id' => $tax->id]]]);
        $document = app(DocumentService::class)->post($document, $owner->id);
        $historical = $document->fresh('lines');
        $contact->update(['name' => 'Current Changed Customer']);
        DB::table('tax_codes')->where('id', $tax->id)->update(['rate' => '0.100000', 'name' => 'Current Changed VAT']);
        CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD', 'rate' => '1900', 'effective_date' => '2026-10-22']);
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $package = $this->package($export);
        $row = $package['records']['business_documents'][0];
        self::assertSame('1500.12345678', $row['exchange_rate']);
        self::assertSame($historical->total_minor, $row['total_minor']);
        self::assertEquals($historical->customer_snapshot, $row['customer_snapshot']);
        self::assertSame('0.075000', $package['records']['business_document_lines'][0]['metadata']['tax']['rate']);
        self::assertSame($historical->metadata['base_total_minor'], $row['metadata']['base_total_minor']);
        $before = $this->businessState();
        $inspection = $this->inspect($company, $owner, $export);
        self::assertSame('reviewed', $inspection->status, json_encode($inspection->report['errors']));
        self::assertSame($before, $this->businessState());
        self::assertFalse($inspection->report['execution_available']);
        self::assertStringContainsString('0 journals', $inspection->report['accounting_impact']);
        self::assertSame([], $inspection->report['errors']);
        self::assertSame($package['manifest']['counts'], $inspection->report['counts']);
    }

    public function test_valid_and_malformed_uploads_create_inspection_evidence_only_and_execution_requires_an_explicit_plan(): void
    {
        [$owner, $company, $contact] = $this->fixture();
        $this->document($company, $owner, $contact);
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $before = $this->businessState();
        $valid = $this->inspect($company, $owner, $export);
        self::assertSame('reviewed', $valid->status);
        $bad = app(RestoreInspection::class)->inspect($company, $owner, UploadedFile::fake()->createWithContent('bad.zip', 'synthetic-not-a-zip'));
        self::assertSame('blocked', $bad->status);
        self::assertNotEmpty($bad->report['errors']);
        self::assertSame($before, $this->businessState());
        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('payments')->count());
        $this->postJson('/admin/settings/portability/inspections/'.$valid->id.'/execute', [])->assertUnprocessable()->assertJsonValidationErrors(['fingerprint', 'company_name', 'confirmed']);
        $this->get('/admin/settings/portability/inspections/'.$valid->id.'/report.json')->assertOk()->assertHeader('Content-Type', 'application/json');
        $report = json_decode($this->get('/admin/settings/portability/inspections/'.$valid->id.'/report.json')->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($report['report']['execution_available']);
        self::assertArrayNotHasKey('target_fingerprint', $report['report']);
    }

    public function test_artifacts_are_actor_private_and_rechecked_after_company_switch_revocation_expiry_and_tamper(): void
    {
        [$owner, $company] = $this->fixture();
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $url = '/admin/settings/portability/exports/'.$artifact->id.'/download';
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $other = $this->user('Synthetic Other Administrator');
        app(CompanyBootstrapService::class)->bootstrap($company, $other);
        $this->flushSession();
        $this->actingAs($other)->withSession(['company_id' => $company->id])->get($url)->assertNotFound();
        $foreign = Company::create(['name' => 'Synthetic Other Company', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign, $owner);
        $this->flushSession();
        $this->actingAs($owner)->withSession(['company_id' => $foreign->id])->get($url)->assertNotFound();
        $this->withSession(['company_id' => $company->id]);
        $company->users()->updateExistingPivot($owner->id, ['status' => 'suspended']);
        $this->get($url)->assertForbidden();
        $company->users()->updateExistingPivot($owner->id, ['status' => 'active']);
        $path = $artifact->path;
        Storage::disk('local')->put($path, 'tampered artifact');
        $this->get($url)->assertConflict();
        $artifact->update(['expires_at' => now()->subSecond()]);
        $this->get($url)->assertStatus(410);
        self::assertFalse(Storage::disk('local')->exists($path));
        self::assertSame('expired', $artifact->fresh()->status);
        self::assertNull($artifact->fresh()->path);
    }

    public function test_mapping_plan_is_nonexecuting_tenant_safe_and_detects_same_timestamp_changes_and_new_records(): void
    {
        [$owner, $company, $contact] = $this->fixture();
        $this->document($company, $owner, $contact);
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $inspection = $this->inspect($company, $owner, $export);
        self::assertSame('reviewed', $inspection->status);
        $service = app(RestoreInspection::class);
        $candidate = collect($inspection->report['candidates'])->firstWhere('entity', 'contacts');
        try {
            $service->savePlan($company, $owner, $inspection, [$candidate['source_ref'] => 'contacts:999999'], true);
            self::fail('Injected local mapping accepted.');
        } catch (DomainException $failure) {
            self::assertStringContainsString('proposed', $failure->getMessage());
        }
        $before = $this->businessState();
        $service->savePlan($company, $owner, $inspection, [$candidate['source_ref'] => $candidate['source_ref']], true);
        $plan = $inspection->fresh()->report['plan'];
        self::assertFalse($plan['execution_available']);
        self::assertSame(0, $plan['summary']['created']);
        self::assertSame(0, $plan['summary']['journals_posted']);
        $service->checkPlan($company, $owner, $inspection->fresh(), $plan['fingerprint']);
        self::assertSame($before, $this->businessState());
        $oldTimestamp = $contact->getRawOriginal('updated_at');
        DB::table('contacts')->where('id', $contact->id)->update(['name' => 'Changed in same timestamp', 'updated_at' => $oldTimestamp]);
        try {
            $service->checkPlan($company, $owner, $inspection->fresh(), $plan['fingerprint']);
            self::fail('Same-timestamp stale plan accepted.');
        } catch (DomainException $failure) {
            self::assertStringContainsString('changed', $failure->getMessage());
        }
        $inspection = $this->inspect($company, $owner, $export);
        $service->savePlan($company, $owner, $inspection, [], true);
        $plan = $inspection->fresh()->report['plan'];
        Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'New record after planning']);
        try {
            $service->checkPlan($company, $owner, $inspection->fresh(), $plan['fingerprint']);
            self::fail('Target insertion stale plan accepted.');
        } catch (DomainException $failure) {
            self::assertStringContainsString('changed', $failure->getMessage());
        }
    }

    public function test_foreign_source_inspection_and_expired_plans_remain_read_only(): void
    {
        [$owner, $source, $contact] = $this->fixture();
        $this->document($source, $owner, $contact);
        $export = app(CompanyExport::class)->create($source, $owner, 'company');
        $target = Company::create(['name' => 'Synthetic Target Company', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($target, $owner);
        $inspection = $this->inspect($target, $owner, $export);
        self::assertSame('reviewed', $inspection->status);
        self::assertTrue($inspection->report['foreign_company']);
        $before = $this->businessState();
        $service = app(RestoreInspection::class);
        $service->savePlan($target, $owner, $inspection, [], true);
        $plan = $inspection->fresh()->report['plan'];
        $this->travel(config('portability.plan_minutes') + 1)->minutes();
        try {
            $service->checkPlan($target, $owner, $inspection->fresh(), $plan['fingerprint']);
            self::fail('Expired plan accepted.');
        } catch (DomainException $failure) {
            self::assertStringContainsString('expired', $failure->getMessage());
        }
        self::assertSame($before, $this->businessState());
        self::assertSame(0, DB::table('business_documents')->where('company_id', $target->id)->count());
        self::assertSame(0, DB::table('journal_entries')->where('company_id', $target->id)->count());
    }
}

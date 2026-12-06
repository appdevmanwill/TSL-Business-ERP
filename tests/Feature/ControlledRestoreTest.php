<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Attachment;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\AssetRegisterService;
use App\Services\AttachmentService;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentService;
use App\Services\FixedAssetService;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreExecution;
use App\Services\Portability\RestoreInspection;
use App\Services\Portability\RestoreMapping;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ControlledRestoreTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $history = false, int $contacts = 1, ?callable $beforeExport = null): array
    {
        $this->withoutVite();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 10, 22)->startOfDay());
        $actor = User::create(['name' => 'Synthetic Restore Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $source = Company::create(['name' => 'Synthetic Restore Source', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        $target = Company::create(['name' => 'Synthetic Restore Target', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        foreach ([$source, $target] as $company) {
            app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        }
        for ($i = 0; $i < $contacts; $i++) {
            Contact::create(['company_id' => $source->id, 'type' => 'customer', 'name' => 'Synthetic Buyer '.$i, 'currency' => 'NGN']);
        }
        if ($history) {
            $doc = app(DocumentService::class)->create($source->id, ['type' => 'invoice', 'contact_mode' => 'existing', 'contact_id' => Contact::where('company_id', $source->id)->value('id'),
                'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Recorded service', 'quantity' => '1', 'unit_price_minor' => 10000]]], $actor->id);
            app(DocumentService::class)->post($doc, $actor->id);
            app(PaymentService::class)->post($source->id, ['direction' => 'receipt', 'contact_id' => $doc->contact_id, 'currency' => 'NGN', 'exchange_rate' => '1', 'payment_date' => '2026-10-22',
                'amount_minor' => 4000, 'cash_account_id' => Account::where('company_id', $source->id)->where('subtype', 'cash')->value('id'),
                'allocations' => [['document_id' => $doc->id, 'document_amount_minor' => 4000, 'payment_amount_minor' => 4000]]], $actor->id);
        }
        if ($beforeExport) {
            $beforeExport($source, $target, $actor);
        }
        $archive = app(CompanyExport::class)->create($source, $actor, 'company');
        $path = app(PrivateArtifacts::class)->absolute($archive);
        $artifact = app(RestoreInspection::class)->inspect($target, $actor, new UploadedFile($path, 'synthetic.zip', 'application/zip', null, true));
        self::assertSame('reviewed', $artifact->status, json_encode($artifact->report['errors']));
        $this->actingAs($actor)->withSession(['company_id' => $target->id]);
        $choices = [];
        foreach (DB::table('portability_review_records')->where('artifact_id', $artifact->id)->get() as $row) {
            $choice = 'skip';
            if ($row->entity === 'contacts' || ($history && in_array($row->entity, RestoreMapping::HISTORY_ENTITIES, true))) {
                $choice = 'new';
            }
            $choices[$row->source_ref] = $choice;
        }
        // Account identity is reviewed by code, then resolved to current-company IDs.
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        foreach (app(PackageInspector::class)->rows($path, $manifest) as $item) {
            if ($item['entity'] === 'accounts') {
                $choices[$item['record']['ref']] = 'accounts:'.Account::where('company_id', $target->id)->where('code', $item['record']['code'])->value('id');
            }
        }
        foreach (array_chunk($choices, 50, true) as $page) {
            app(RestoreMapping::class)->save($target, $actor, $artifact, $page);
        }

        return [$actor, $source, $target, $artifact, $choices, $path];
    }

    private function finish(Company $target, User $actor, $artifact, array $plan): array
    {
        $last = -1;
        do {
            $report = app(RestoreExecution::class)->step($target, $actor, $artifact->fresh(), $plan['fingerprint'], $target->name);
            self::assertGreaterThan($last, $report['completed_units'], 'An incomplete import must advance its checkpoint.');
            $last = $report['completed_units'];
        } while ($report['status'] !== 'completed');

        return $report;
    }

    public function test_restore_plan_rejects_a_new_bank_profile_on_an_already_assigned_ledger(): void
    {
        [$actor, , $target, $artifact] = $this->fixture(beforeExport: function (Company $source, Company $target) {
            foreach ([$source, $target] as $company) {
                BankAccount::create(['company_id' => $company->id, 'currency' => 'NGN', 'name' => 'Synthetic bank '.$company->id,
                    'ledger_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id')]);
            }
        });
        $bank = DB::table('portability_review_records')->where('artifact_id', $artifact->id)->where('entity', 'bank_accounts')->sole();
        app(RestoreMapping::class)->save($target, $actor, $artifact, [$bank->source_ref => 'new']);
        try {
            app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
            $this->fail('Restore preparation accepted a ledger that already belonged to a bank profile.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('dedicated ledger', $error->getMessage());
        }
        $this->assertSame(1, BankAccount::where('company_id', $target->id)->count());
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_restore_plan_requires_separate_ledgers_for_two_legacy_bank_profiles(): void
    {
        [$actor, , $target, $artifact] = $this->fixture(beforeExport: function (Company $source) {
            $ledgerId = Account::where('company_id', $source->id)->where('code', '1000')->value('id');
            DB::table('bank_accounts')->insert([
                ['company_id' => $source->id, 'currency' => 'NGN', 'name' => 'Synthetic pooled source 1', 'ledger_account_id' => $ledgerId, 'active' => true],
                ['company_id' => $source->id, 'currency' => 'NGN', 'name' => 'Synthetic pooled source 2', 'ledger_account_id' => $ledgerId, 'active' => false],
            ]);
        });
        $refs = DB::table('portability_review_records')->where('artifact_id', $artifact->id)->where('entity', 'bank_accounts')
            ->orderBy('source_ref')->pluck('source_ref')->all();
        $this->assertCount(2, $refs);
        app(RestoreMapping::class)->save($target, $actor, $artifact, array_fill_keys($refs, 'new'));
        try {
            app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
            $this->fail('The restore plan accepted two new bank profiles on one ledger.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('dedicated ledger', $error->getMessage());
        }
        $this->assertSame(0, BankAccount::where('company_id', $target->id)->count());

        app(RestoreMapping::class)->save($target, $actor, $artifact, [$refs[1] => 'skip']);
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
        $this->finish($target, $actor, $artifact, $plan);
        $bank = BankAccount::where('company_id', $target->id)->sole();
        $this->assertSame(Account::where('company_id', $target->id)->where('code', '1000')->sole()->id, $bank->ledger_account_id);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_complete_mapping_pages_include_records_beyond_the_old_200_limit(): void
    {
        [$actor, , $target, $artifact] = $this->fixture(false, 225);
        $page = app(RestoreMapping::class)->page($target, $actor, $artifact, 5);
        self::assertGreaterThan(200, $page['total']);
        self::assertNotEmpty($page['data']);
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
        $report = $this->finish($target, $actor, $artifact, $plan);
        self::assertSame(225, Contact::where('company_id', $target->id)->count());
        self::assertSame(0, $report['journals']);
    }

    public function test_master_restore_and_repeat_execution_do_not_duplicate_known_source_identity(): void
    {
        [$actor, , $target, $artifact] = $this->fixture();
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
        $report = $this->finish($target, $actor, $artifact, $plan);
        $again = app(RestoreExecution::class)->step($target, $actor, $artifact->fresh(), $plan['fingerprint'], $target->name);
        self::assertSame($report, $again);
        self::assertSame(1, Contact::where('company_id', $target->id)->count());
        self::assertSame(0, JournalEntry::where('company_id', $target->id)->count());
        $newPlan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
        $reused = $this->finish($target, $actor, $artifact, $newPlan);
        self::assertSame(1, $reused['reused']);
        self::assertSame(1, Contact::where('company_id', $target->id)->count());
    }

    public function test_contact_tax_profile_round_trips_with_legacy_contacts_in_the_same_archive(): void
    {
        [$actor, , $target, $artifact, , $path] = $this->fixture(false, 2, function (Company $source) {
            Contact::where('company_id', $source->id)->where('name', 'Synthetic Buyer 0')->sole()->update([
                'tax_id' => 'SYNTHETIC-TIN', 'registration_number' => 'BN 000009', 'entity_type' => 'sole_proprietor',
            ]);
        });
        $inspector = app(PackageInspector::class);
        $records = [];
        foreach ($inspector->rows($path, $inspector->inspect($path)['manifest']) as $item) {
            if ($item['entity'] === 'contacts') {
                $records[$item['record']['name']] = $item['record'];
            }
        }
        self::assertSame('BN 000009', $records['Synthetic Buyer 0']['registration_number']);
        self::assertSame('sole_proprietor', $records['Synthetic Buyer 0']['entity_type']);
        self::assertArrayNotHasKey('registration_number', $records['Synthetic Buyer 1']);
        self::assertArrayNotHasKey('entity_type', $records['Synthetic Buyer 1']);
        self::assertSame(0, Contact::where('company_id', $target->id)->count());

        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
        $this->finish($target, $actor, $artifact, $plan);
        $restored = Contact::where('company_id', $target->id)->get()->keyBy('name');
        self::assertCount(2, $restored);
        self::assertSame('SYNTHETIC-TIN', $restored['Synthetic Buyer 0']->tax_id);
        self::assertSame('BN 000009', $restored['Synthetic Buyer 0']->registration_number);
        self::assertSame('sole_proprietor', $restored['Synthetic Buyer 0']->entity_type);
        self::assertNull($restored['Synthetic Buyer 1']->registration_number);
        self::assertNull($restored['Synthetic Buyer 1']->entity_type);
        self::assertSame(0, JournalEntry::where('company_id', $target->id)->count());
    }

    public function test_recorded_invoice_payment_allocations_and_journals_restore_as_one_financial_unit(): void
    {
        [$actor, , $target, $artifact] = $this->fixture(true);
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
        $report = $this->finish($target, $actor, $artifact, $plan);
        self::assertSame(2, $report['journals']);
        self::assertSame(2, JournalEntry::where('company_id', $target->id)->count());
        $invoice = BusinessDocument::where('company_id', $target->id)->firstOrFail();
        self::assertSame(10000, $invoice->total_minor);
        self::assertSame(6000, $invoice->balance_minor);
        self::assertSame(1, $invoice->allocations()->count());
        self::assertSame(1, Payment::where('company_id', $target->id)->count());
        self::assertSame(10000, (int) DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('accounts.company_id', $target->id)->where('accounts.type', 'income')->sum('credit_minor'));
        $this->finish($target, $actor, $artifact, $plan);
        self::assertSame(2, JournalEntry::where('company_id', $target->id)->count());
    }

    public function test_financial_unit_rolls_back_when_target_period_is_locked(): void
    {
        [$actor, , $target, $artifact] = $this->fixture(true);
        AccountingPeriod::where('company_id', $target->id)->whereDate('starts_on', '<=', '2026-10-22')->whereDate('ends_on', '>=', '2026-10-22')->update(['status' => 'locked']);
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
        try {
            $this->finish($target, $actor, $artifact, $plan);
            self::fail('Closed period accepted.');
        } catch (DomainException) {
        }
        self::assertSame(0, JournalEntry::where('company_id', $target->id)->count());
        self::assertSame(0, BusinessDocument::where('company_id', $target->id)->count());
        self::assertSame(0, Payment::where('company_id', $target->id)->count());
        self::assertSame(1, Contact::where('company_id', $target->id)->count());
    }

    public function test_same_timestamp_target_change_invalidates_execution_before_business_writes(): void
    {
        [$actor, , $target, $artifact] = $this->fixture();
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'master');
        $account = Account::where('company_id', $target->id)->first();
        $account->update(['name' => 'Material same-time change']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('target records changed');
        app(RestoreExecution::class)->step($target, $actor, $artifact->fresh(), $plan['fingerprint'], $target->name);
    }

    public function test_historical_asset_acquisition_depreciation_and_private_source_line_restore_together(): void
    {
        [$actor,$source,$target,$artifact] = $this->fixture(true, 1, function ($source, $target, $actor) {
            $ids = Account::where('company_id', $source->id)->pluck('id', 'code');
            $asset = app(AssetRegisterService::class)->create($source, $actor, ['name' => 'Synthetic portable asset', 'category' => 'Equipment', 'asset_account_id' => $ids['1500'], 'accum_depr_account_id' => $ids['1510'], 'depr_expense_account_id' => $ids['6100'], 'cash_account_id' => $ids['1000'], 'acquired_on' => '2026-01-01', 'cost' => '1200', 'residual_value' => '0', 'useful_life_months' => 12, 'currency' => 'NGN', 'exchange_rate' => '1', 'mode' => 'cash_purchase', 'confirmed' => true, 'reference' => 'Synthetic portable purchase']);
            app(FixedAssetService::class)->depreciate($asset, '2026-01-31', $actor->id);
        });
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
        $report = $this->finish($target, $actor, $artifact, $plan);
        $asset = FixedAsset::where('company_id', $target->id)->firstOrFail();
        self::assertSame(10000, $asset->accumulated_depreciation_minor);
        self::assertNotNull($asset->acquisition_line_id);
        self::assertSame(4, $report['journals']);
        self::assertSame(0, app(FixedAssetService::class)->depreciate($asset, '2026-01-31', $actor->id));
        self::assertSame(1, JournalEntry::where('company_id', $target->id)->where('source_type', 'fixed_asset_acquisition')->where('source_id', $asset->id)->count());
    }

    public function test_historical_restore_retains_actual_private_attachment_bytes_without_source_paths(): void
    {
        [$actor,$source,$target,$artifact] = $this->fixture(true, 1, function ($source, $target, $actor) {
            app(AttachmentService::class)->store($source->id, BusinessDocument::where('company_id', $source->id)->firstOrFail(), UploadedFile::fake()->createWithContent('synthetic-evidence.txt', 'SYNTHETIC PRIVATE EVIDENCE BYTES'), $actor->id);
        });
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
        $report = $this->finish($target, $actor, $artifact, $plan);
        $file = Attachment::where('company_id', $target->id)->firstOrFail();
        self::assertSame(1, $report['files']);
        self::assertSame('SYNTHETIC PRIVATE EVIDENCE BYTES', Storage::disk('local')->get($file->path));
        self::assertStringStartsWith('companies/'.$target->id.'/attachments/', $file->path);
        self::assertSame($target->id, $file->company_id);
    }

    public function test_operational_draft_mode_uses_normal_document_rules_without_restoring_posted_approval(): void
    {
        [$actor,$source,$target,$artifact] = $this->fixture(false, 1, function ($source, $target, $actor) {
            app(DocumentService::class)->create($source->id, ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Portable draft', 'quantity' => '1', 'unit_price_minor' => 12345]]], $actor->id);
        });
        $choices = app(RestoreMapping::class)->choices($target, $artifact);
        foreach (DB::table('portability_review_records')->where('artifact_id', $artifact->id)->whereIn('entity', ['business_documents', 'business_document_lines'])->get() as $row) {
            $choices[$row->source_ref] = 'new';
        }foreach (array_chunk($choices, 50, true) as $page) {
            app(RestoreMapping::class)->save($target, $actor, $artifact, $page);
        }
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'drafts');
        $this->finish($target, $actor, $artifact, $plan);
        $doc = BusinessDocument::where('company_id', $target->id)->firstOrFail();
        self::assertSame('draft', $doc->status);
        self::assertSame(12345, $doc->total_minor);
        self::assertSame(0, JournalEntry::where('company_id', $target->id)->count());
    }

    public function test_financial_mode_rejects_functional_currency_mismatch_before_any_business_write(): void
    {
        [$actor,,$target,$artifact] = $this->fixture(true);
        $target->update(['base_currency' => 'USD']);
        $before = BusinessDocument::where('company_id', $target->id)->count();
        try {
            app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
            self::fail('Cross-functional history accepted.');
        } catch (DomainException $error) {
            self::assertStringContainsString('same functional currency', $error->getMessage());
        }self::assertSame($before, BusinessDocument::where('company_id', $target->id)->count());
    }

    public function test_document_level_discount_and_tax_round_trip_as_mapped_unsigned_operational_draft(): void
    {
        [$actor, $source, $target, $artifact] = $this->fixture(false, 1, function ($source, $target, $actor) {
            $this->adjustedDocument($source, $actor);
        });
        $choices = app(RestoreMapping::class)->choices($target, $artifact);
        foreach (DB::table('portability_review_records')->where('artifact_id', $artifact->id)->get() as $row) {
            if (in_array($row->entity, ['business_documents', 'business_document_lines'], true)) {
                $choices[$row->source_ref] = 'new';
            }
        }
        $sourceTax = TaxCode::where('company_id', $source->id)->where('code', 'VAT7.5')->value('id');
        $targetTax = TaxCode::where('company_id', $target->id)->where('code', 'VAT7.5')->value('id');
        $choices['tax_codes:'.$sourceTax] = 'tax_codes:'.$targetTax;
        foreach (array_chunk($choices, 50, true) as $page) {
            app(RestoreMapping::class)->save($target, $actor, $artifact, $page);
        }
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'drafts');
        $this->finish($target, $actor, $artifact, $plan);
        $document = BusinessDocument::where('company_id', $target->id)->where('reference', 'DOCUMENT-ADJUSTMENT-ROUNDTRIP')->firstOrFail();
        self::assertSame('draft', $document->status);
        self::assertNull($document->signature_confirmation);
        self::assertSame(9676, $document->total_minor);
        self::assertSame(1000, $document->metadata['document_adjustments']['discount_minor']);
        self::assertSame($targetTax, $document->metadata['document_adjustments']['input']['tax_code_id']);
        self::assertSame(Account::where('company_id', $target->id)->where('code', '4000')->value('id'), $document->metadata['document_adjustments']['input']['account_id']);
        self::assertSame('Services', $document->metadata['document_adjustments']['input']['sales_category']);
        self::assertSame(0, JournalEntry::where('company_id', $target->id)->count());
    }

    public function test_historical_document_adjustments_and_approval_use_portable_references_and_target_ids(): void
    {
        [$actor, $source, $target, $artifact, $choices, $path] = $this->fixture(true, 1, function ($source, $target, $actor) {
            $document = $this->adjustedDocument($source, $actor);
            $document = app(DocumentLifecycleService::class)->approve($document, $actor, $document->fresh()->draftRevision());
            app(DocumentService::class)->post($document, $actor->id);
        });
        $sourceTax = TaxCode::where('company_id', $source->id)->where('code', 'VAT7.5')->value('id');
        $targetTax = TaxCode::where('company_id', $target->id)->where('code', 'VAT7.5')->value('id');
        $choices['tax_codes:'.$sourceTax] = 'tax_codes:'.$targetTax;
        foreach (array_chunk($choices, 50, true) as $page) {
            app(RestoreMapping::class)->save($target, $actor, $artifact, $page);
        }
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        foreach (app(PackageInspector::class)->rows($path, $manifest) as $item) {
            if ($item['entity'] === 'business_documents' && ($item['record']['reference'] ?? '') === 'DOCUMENT-ADJUSTMENT-ROUNDTRIP') {
                self::assertStringStartsWith('accounts:', $item['record']['metadata']['document_adjustments']['input']['account_id']);
                self::assertSame('tax_codes:'.$sourceTax, $item['record']['metadata']['document_adjustments']['input']['tax_code_id']);
                self::assertSame('actors:'.$actor->id, $item['record']['metadata']['approval']['user_id']);
            }
        }
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
        $this->finish($target, $actor, $artifact, $plan);
        $document = BusinessDocument::where('company_id', $target->id)->where('reference', 'DOCUMENT-ADJUSTMENT-ROUNDTRIP')->firstOrFail();
        self::assertSame(9676, $document->total_minor);
        self::assertSame($targetTax, $document->metadata['document_adjustments']['input']['tax_code_id']);
        self::assertSame(Account::where('company_id', $target->id)->where('code', '4000')->value('id'), $document->metadata['document_adjustments']['input']['account_id']);
        self::assertSame($actor->id, $document->metadata['approval']['user_id']);
        self::assertSame(3, JournalEntry::where('company_id', $target->id)->count());
    }

    private function adjustedDocument(Company $company, User $actor): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'reference' => 'DOCUMENT-ADJUSTMENT-ROUNDTRIP', 'accounting' => ['account_id' => Account::where('company_id', $company->id)->where('code', '4000')->value('id'),
                'discount_type' => 'percentage', 'discount_value' => '10', 'tax_code_id' => TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->value('id'), 'sales_category' => 'Services'],
            'lines' => [['description' => 'Adjusted portable draft', 'quantity' => '1', 'unit_price_minor' => 10001]]], $actor->id);
    }

    public function test_revoked_execute_permission_and_other_company_artifact_do_not_execute(): void
    {
        [$actor,$source,$target,$artifact] = $this->fixture(true);
        $plan = app(RestoreExecution::class)->prepare($target, $actor, $artifact->fresh(), 'historical');
        $this->withSession(['company_id' => $source->id])->postJson('/admin/settings/portability/inspections/'.$artifact->id.'/execute', ['fingerprint' => $plan['fingerprint'], 'company_name' => $target->name, 'confirmed' => true])->assertNotFound();
        $permission = Permission::where('slug', 'portability.execute')->value('id');
        $actor->roles()->where('roles.company_id', $target->id)->first()->permissions()->detach($permission);
        $this->withSession(['company_id' => $target->id])->postJson('/admin/settings/portability/inspections/'.$artifact->id.'/execute', ['fingerprint' => $plan['fingerprint'], 'company_name' => $target->name, 'confirmed' => true])->assertForbidden();
        self::assertSame(0, BusinessDocument::where('company_id', $target->id)->count());
    }
}

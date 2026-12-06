<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\DocumentTemplate;
use App\Models\NumberSequence;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentSettingsService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class DocumentSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/admin/settings/documents';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function company(): array
    {
        $owner = User::create(['name' => 'Synthetic document owner', 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic company', 'slug' => Str::lower(Str::random(16)), 'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);

        return [$owner, $company];
    }

    private function login(User $owner, Company $company): void
    {
        $this->flushSession();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->from(self::BASE);
    }

    private function bank(Company $company): BankAccount
    {
        return BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => Account::where('company_id', $company->id)->where('subtype', 'cash')->value('id'),
            'name' => 'Synthetic bank account', 'bank_name' => 'Synthetic Bank', 'account_number' => '0123456789', 'currency' => $company->base_currency, 'active' => true]);
    }

    public function test_settings_and_mutations_require_current_company_permission(): void
    {
        [$owner, $company] = $this->company();
        $member = User::create(['name' => 'Synthetic member', 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company->users()->attach($member->id, ['status' => 'active']);
        $this->login($member, $company);
        $this->get(self::BASE)->assertForbidden();
        foreach (['company', 'defaults', 'currencies'] as $endpoint) {
            $this->put(self::BASE.'/'.$endpoint, [])->assertForbidden();
        }
        foreach (['templates', 'rates', 'banks', 'signatories', 'letterhead'] as $endpoint) {
            $this->post(self::BASE.'/'.$endpoint, [])->assertForbidden();
        }
        $this->login($owner, $company);
        $response = $this->get(self::BASE);
        self::assertNull($response->headers->get('Location'), 'Unexpected settings redirect: '.($response->headers->get('Location') ?? 'none'));
        $response->assertSessionHasNoErrors()->assertOk()->assertInertia(fn (Assert $page) => $page->component('Admin/DocumentSettings')
            ->where('companyRecord.id', $company->id)->where('defaults.currency', 'NGN')->has('numberSequences', 6));
    }

    public function test_company_identity_changes_are_audited_and_base_currency_is_protected(): void
    {
        [$owner, $company] = $this->company();
        $this->login($owner, $company);
        $this->put(self::BASE.'/company', ['name' => 'Synthetic revised name', 'legal_name' => 'Synthetic Ltd', 'address' => 'Synthetic address', 'tin' => 'SYNTHETIC-TIN', 'vat_number' => 'SYNTHETIC-VAT'])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('SYNTHETIC-TIN', $company->fresh()->tin);
        self::assertSame('Synthetic revised name', $company->fresh()->name);
        self::assertTrue(AuditEvent::where('company_id', $company->id)->where('event', 'company.document_identity.updated')->exists());
        $this->put(self::BASE.'/company', ['name' => 'Synthetic revised name', 'base_currency' => 'USD'])->assertSessionHasErrors('base_currency');
        self::assertSame('NGN', $company->fresh()->base_currency);
    }

    public function test_defaults_save_layout_payment_stages_and_owned_bank_signatory_selections(): void
    {
        [$owner, $company] = $this->company();
        $bank = $this->bank($company);
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic officer', 'title' => 'Director', 'active' => true]);
        $this->login($owner, $company);
        $defaults = app(DocumentSettingsService::class)->defaults($company->id);
        $defaults['presentation']['theme_color'] = '#123456';
        $defaults['bank_account_ids'] = [$bank->id];
        $defaults['signatory_ids'] = [$signatory->id];
        $defaults['payment_terms'] = ['mode' => 'percentage', 'text' => 'Synthetic terms', 'stages' => [['label' => 'Advance', 'percentage' => '70'], ['label' => 'Balance', 'percentage' => '30']]];
        $this->put(self::BASE.'/defaults', ['defaults' => $defaults])->assertRedirect()->assertSessionHasNoErrors();
        $saved = app(DocumentSettingsService::class)->defaults($company->id);
        self::assertSame('#123456', $saved['presentation']['theme_color']);
        self::assertSame('70.00', $saved['payment_terms']['stages'][0]['percentage']);
        self::assertSame([$bank->id], $saved['bank_account_ids']);
        self::assertSame([$signatory->id], $saved['signatory_ids']);
        self::assertTrue(AuditEvent::where('company_id', $company->id)->where('event', 'document.defaults.updated')->exists());
    }

    public function test_defaults_reject_foreign_and_inactive_references_and_invalid_payment_percentages(): void
    {
        [$owner, $company] = $this->company();
        [, $foreign] = $this->company();
        $bank = $this->bank($foreign);
        $signatory = Signatory::create(['company_id' => $foreign->id, 'name' => 'Foreign officer', 'active' => true]);
        $layout = app(DocumentSettingsService::class)->defaults($company->id)['presentation'];
        $template = DocumentTemplate::create(['company_id' => $foreign->id, 'name' => 'Foreign layout', 'version' => 1, 'schema' => $layout, 'active' => true]);
        $this->login($owner, $company);
        foreach (['bank_account_ids' => [$bank->id], 'signatory_ids' => [$signatory->id], 'template_id' => $template->id] as $key => $value) {
            $defaults = app(DocumentSettingsService::class)->defaults($company->id);
            $defaults[$key] = $value;
            $this->put(self::BASE.'/defaults', ['defaults' => $defaults])->assertSessionHasErrors();
        }
        $local = $this->bank($company);
        $local->update(['active' => false]);
        $defaults = app(DocumentSettingsService::class)->defaults($company->id);
        $defaults['bank_account_ids'] = [$local->id];
        $this->put(self::BASE.'/defaults', ['defaults' => $defaults])->assertSessionHasErrors('defaults.bank_account_ids.0');
        $defaults['bank_account_ids'] = [];
        $defaults['payment_terms'] = ['mode' => 'percentage', 'text' => '', 'stages' => [['label' => 'Advance', 'percentage' => '70'], ['label' => 'Balance', 'percentage' => '40']]];
        $this->put(self::BASE.'/defaults', ['defaults' => $defaults])->assertSessionHasErrors();
        self::assertNull(app(SettingService::class)->get($company->id, 'document_defaults'));
    }

    public function test_templates_create_immutable_named_revisions_and_reject_unbounded_schema(): void
    {
        [$owner, $company] = $this->company();
        $this->login($owner, $company);
        $schema = app(DocumentSettingsService::class)->defaults($company->id)['presentation'];
        $this->post(self::BASE.'/templates', ['name' => 'Synthetic standard', 'schema' => $schema])->assertRedirect()->assertSessionHasNoErrors();
        $schema['theme_color'] = '#654321';
        $this->post(self::BASE.'/templates', ['name' => 'Synthetic standard', 'schema' => $schema])->assertRedirect()->assertSessionHasNoErrors();
        $versions = DocumentTemplate::where('company_id', $company->id)->orderBy('version')->get();
        self::assertSame([1, 2], $versions->pluck('version')->all());
        self::assertNotSame($versions[0]->schema['theme_color'], $versions[1]->schema['theme_color']);
        $schema['raw_html'] = '<script>untrusted</script>';
        $this->post(self::BASE.'/templates', ['name' => 'Unsafe layout', 'schema' => $schema])->assertSessionHasErrors('presentation');
        self::assertSame(2, DocumentTemplate::where('company_id', $company->id)->count());
    }

    public function test_rate_history_resolves_by_effective_date_and_never_rewrites_existing_document_rate(): void
    {
        [$owner, $company] = $this->company();
        [, $foreign] = $this->company();
        $this->login($owner, $company);
        $document = BusinessDocument::create(['company_id' => $company->id, 'type' => 'invoice', 'number' => 'SYNTHETIC-HISTORY', 'status' => 'posted', 'issue_date' => '2026-10-01', 'currency' => 'USD', 'exchange_rate' => '1500.12345678', 'total_minor' => 10000, 'balance_minor' => 10000]);
        $post = fn (array $values) => $this->post(self::BASE.'/rates', $values + ['currency' => 'USD', 'effective_date' => '2026-10-01', 'active' => true]);
        $post(['rate' => '1550.12345678'])->assertRedirect()->assertSessionHasNoErrors();
        $post(['rate' => '1600', 'effective_date' => '2026-10-15'])->assertRedirect()->assertSessionHasNoErrors();
        $post(['rate' => '1700', 'effective_date' => '2026-10-15'])->assertRedirect()->assertSessionHasNoErrors();
        $post(['rate' => '1800', 'effective_date' => '2026-10-16', 'active' => false])->assertRedirect()->assertSessionHasNoErrors();
        $post(['rate' => '1900', 'effective_date' => '2026-11-01'])->assertRedirect()->assertSessionHasNoErrors();
        CurrencyRate::create(['company_id' => $foreign->id, 'base_currency' => 'NGN', 'currency' => 'USD', 'rate' => '9999', 'effective_date' => '2026-10-22', 'active' => true]);
        $settings = app(DocumentSettingsService::class);
        self::assertSame('1.00000000', $settings->resolveRate($company->id, 'NGN', '2026-10-22'));
        self::assertNull($settings->resolveRate($company->id, 'USD', '2026-09-30'));
        self::assertSame('1550.12345678', $settings->resolveRate($company->id, 'USD', '2026-10-14'));
        self::assertSame('1700.00000000', $settings->resolveRate($company->id, 'USD', '2026-10-22'));
        self::assertSame('1900.00000000', $settings->resolveRate($company->id, 'USD', '2026-11-01'));
        self::assertSame('1500.12345678', $document->fresh()->exchange_rate);
        self::assertSame(5, CurrencyRate::where('company_id', $company->id)->count());
    }

    public function test_currency_enablement_preserves_base_and_rate_validation_rejects_invalid_input(): void
    {
        [$owner, $company] = $this->company();
        $this->login($owner, $company);
        $this->put(self::BASE.'/currencies', ['currencies' => ['USD']])->assertSessionHasErrors('currencies');
        $this->put(self::BASE.'/currencies', ['currencies' => ['NGN', 'USD']])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(['NGN', 'USD'], app(DocumentSettingsService::class)->enabledCurrencies($company->id));
        foreach (['0', '-1', '1e3', '1.123456789', '10000000000'] as $value) {
            $this->post(self::BASE.'/rates', ['currency' => 'USD', 'rate' => $value, 'effective_date' => '2026-10-22', 'active' => true])->assertSessionHasErrors();
        }
        $this->post(self::BASE.'/rates', ['currency' => 'EUR', 'rate' => '1500', 'effective_date' => '2026-10-22', 'active' => true])->assertSessionHasErrors('currency');
        $this->post(self::BASE.'/rates', ['currency' => 'USD', 'base_currency' => 'EUR', 'rate' => '1500', 'effective_date' => '2026-10-22', 'active' => true])->assertSessionHasErrors('base_currency');
        self::assertSame(0, CurrencyRate::count());
    }

    public function test_bank_management_reuses_ledger_and_rejects_foreign_accounts(): void
    {
        [$owner, $company] = $this->company();
        [, $foreign] = $this->company();
        $this->login($owner, $company);
        $payload = ['name' => 'Synthetic document bank', 'bank_name' => 'Synthetic institution', 'account_number' => '0012345678', 'active' => true];
        $foreignLedger = Account::where('company_id', $foreign->id)->where('subtype', 'cash')->value('id');
        $this->post(self::BASE.'/banks', $payload + ['ledger_account_id' => $foreignLedger])->assertSessionHasErrors('ledger_account_id');
        $ledger = Account::where('company_id', $company->id)->where('subtype', 'cash')->value('id');
        $this->post(self::BASE.'/banks', $payload + ['ledger_account_id' => $ledger])->assertRedirect()->assertSessionHasNoErrors();
        $bank = BankAccount::where('company_id', $company->id)->firstOrFail();
        $this->put(self::BASE.'/banks/'.$bank->id, array_replace($payload, ['name' => 'Synthetic revised bank', 'active' => false, 'ledger_account_id' => $foreignLedger]))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame($ledger, $bank->fresh()->ledger_account_id);
        self::assertFalse($bank->fresh()->active);
        self::assertSame('NGN', $bank->fresh()->currency);
        $foreignBank = $this->bank($foreign);
        $this->put(self::BASE.'/banks/'.$foreignBank->id, $payload)->assertNotFound();
    }

    public function test_private_letterhead_and_signature_uploads_enforce_authorization_and_tenancy(): void
    {
        Storage::fake('local');
        [$owner, $company] = $this->company();
        [, $foreign] = $this->company();
        $this->login($owner, $company);
        $this->post(self::BASE.'/letterhead', ['letterhead' => UploadedFile::fake()->image('synthetic-header.png', 64, 32)])->assertRedirect()->assertSessionHasNoErrors();
        $path = app(DocumentSettingsService::class)->letterheadPath($company->id);
        self::assertStringStartsWith('companies/'.$company->id.'/documents/letterhead/', $path);
        Storage::disk('local')->assertExists($path);
        $this->get(self::BASE.'/letterhead')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $payload = ['name' => 'Synthetic signatory', 'title' => 'Director', 'active' => true];
        $this->post(self::BASE.'/signatories', $payload + ['signature' => UploadedFile::fake()->image('signature.png', 64, 32)])->assertSessionHasErrors('signature_authorized');
        $this->post(self::BASE.'/signatories', $payload + ['signature' => UploadedFile::fake()->image('signature.png', 64, 32), 'signature_authorized' => true])->assertRedirect()->assertSessionHasNoErrors();
        $signatory = Signatory::where('company_id', $company->id)->firstOrFail();
        $this->get(self::BASE.'/signatories/'.$signatory->id.'/signature')->assertOk();
        $options = app(DocumentSettingsService::class)->options($company->id);
        self::assertArrayNotHasKey('signature_path', $options['signatories'][0]);
        $this->get(self::BASE)->assertOk()->assertInertia(fn (Assert $page) => $page->missing('document_letterhead_path')->missing('managedSignatories.0.signature_path'));
        $foreignSignatory = Signatory::create(['company_id' => $foreign->id, 'name' => 'Foreign', 'signature_path' => $signatory->signature_path, 'active' => true]);
        $this->get(self::BASE.'/signatories/'.$foreignSignatory->id.'/signature')->assertNotFound();
        $this->put(self::BASE.'/signatories/'.$foreignSignatory->id, $payload)->assertNotFound();
        $this->post(self::BASE.'/letterhead', ['letterhead' => UploadedFile::fake()->createWithContent('untrusted.svg', '<svg><script>bad</script></svg>')])->assertSessionHasErrors('letterhead');
        $this->delete(self::BASE.'/letterhead')->assertRedirect()->assertSessionHasNoErrors();
        $this->get(self::BASE.'/letterhead')->assertNotFound();
    }

    public function test_signatories_without_images_can_be_created_and_deactivated(): void
    {
        [$owner, $company] = $this->company();
        $this->login($owner, $company);
        $this->post(self::BASE.'/signatories', ['name' => 'Synthetic officer', 'title' => 'Director', 'active' => true, 'signature_authorized' => false])->assertRedirect()->assertSessionHasNoErrors();
        $signatory = Signatory::where('company_id', $company->id)->firstOrFail();
        $this->put(self::BASE.'/signatories/'.$signatory->id, ['name' => 'Synthetic officer', 'title' => 'Director', 'active' => false])->assertRedirect()->assertSessionHasNoErrors();
        self::assertFalse($signatory->fresh()->active);
        self::assertCount(0, app(DocumentSettingsService::class)->options($company->id)['signatories']);
    }

    public function test_inactive_default_masters_are_visible_warnings_instead_of_hidden_invalid_studio_selections(): void
    {
        [$owner, $company] = $this->company();
        $bank = $this->bank($company);
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Synthetic officer', 'active' => true]);
        $service = app(DocumentSettingsService::class);
        $defaults = $service->defaults($company->id);
        $template = DocumentTemplate::create(['company_id' => $company->id, 'name' => 'Synthetic', 'version' => 1, 'schema' => $defaults['presentation'], 'active' => true]);
        $defaults['template_id'] = $template->id;
        $defaults['bank_account_ids'] = [$bank->id];
        $defaults['signatory_ids'] = [$signatory->id];
        app(SettingService::class)->set($company->id, 'documents', 'document_defaults', $defaults);
        $bank->update(['active' => false]);
        $signatory->update(['active' => false]);
        $template->update(['active' => false]);
        $options = $service->options($company->id);
        self::assertSame([], $options['defaults']['bank_account_ids']);
        self::assertSame([], $options['defaults']['signatory_ids']);
        self::assertNull($options['defaults']['template_id']);
        self::assertCount(3, $options['defaultWarnings']);
        // Resolving safe new-document choices does not mutate persisted history.
        self::assertSame([$bank->id], app(SettingService::class)->get($company->id, 'document_defaults')['bank_account_ids']);
    }

    public function test_numbering_only_advances_and_never_changes_a_reserved_series_format(): void
    {
        [$owner, $company] = $this->company();
        [, $foreign] = $this->company();
        $this->login($owner, $company);
        $sequence = NumberSequence::where('company_id', $company->id)->where('key', 'document:quote')->firstOrFail();
        $this->put(self::BASE.'/numbering/'.$sequence->id, ['prefix' => 'QT-', 'next_number' => 12, 'padding' => 4])->assertRedirect()->assertSessionHasNoErrors();
        $this->put(self::BASE.'/numbering/'.$sequence->id, ['prefix' => 'QT-', 'next_number' => 11, 'padding' => 4])->assertSessionHasErrors('next_number');
        $this->put(self::BASE.'/numbering/'.$sequence->id, ['prefix' => 'RESET-', 'next_number' => 12, 'padding' => 4])->assertSessionHasErrors('prefix');
        $foreignSequence = NumberSequence::where('company_id', $foreign->id)->where('key', 'document:quote')->firstOrFail();
        $this->put(self::BASE.'/numbering/'.$foreignSequence->id, ['prefix' => 'QT-', 'next_number' => 12, 'padding' => 4])->assertNotFound();
        self::assertSame(12, (int) $sequence->fresh()->next_number);
        self::assertSame('QT-', $sequence->fresh()->prefix);
    }

    public function test_additive_migration_round_trip_preserves_legacy_document_financial_fields(): void
    {
        [, $company] = $this->company();
        $document = BusinessDocument::create(['company_id' => $company->id, 'type' => 'quote', 'number' => 'SYNTHETIC-LEGACY',
            'status' => 'draft', 'issue_date' => '2026-10-01', 'currency' => 'USD', 'exchange_rate' => '1550.12345678',
            'subtotal_minor' => 10000, 'tax_minor' => 750, 'total_minor' => 10750, 'balance_minor' => 10750]);
        $migration = require database_path('migrations/2026_10_22_000600_document_studio.php');
        $migration->down();
        self::assertFalse(Schema::hasColumn('business_documents', 'presentation_snapshot'));
        $migration->up();
        $preserved = $document->fresh();
        self::assertSame('SYNTHETIC-LEGACY', $preserved->number);
        self::assertSame('1550.12345678', $preserved->exchange_rate);
        self::assertSame(10750, $preserved->total_minor);
        self::assertNull($preserved->presentation_snapshot);
        self::assertSame(0, DocumentTemplate::count());
        self::assertSame(0, CurrencyRate::count());
    }
}

<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\DocumentRecoveryDraft;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentRecoveryAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->withoutVite();
        $user = User::create(['name' => 'Synthetic Recovery', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Local123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Recovery Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);

        return [$user, $company];
    }

    private function payload(): array
    {
        return ['contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Buyer'], 'issue_date' => '2026-10-24',
            'currency' => 'NGN', 'exchange_rate' => '1', 'notes' => 'Retained notes', 'payment_terms' => ['mode' => 'text', 'text' => 'Net 30'],
            'accounting' => ['discount_type' => 'percentage', 'discount_value' => '10', 'sales_category' => 'Installation'],
            'lines' => [['description' => "First line\nSecond line", 'quantity' => '3', 'unit_price' => '100.01', 'brand' => 'Synthetic', 'uom' => 'pcs', 'custom_values' => ['size' => 'Large']]]];
    }

    public static function types(): array
    {
        return array_map(fn ($type) => [$type], ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit']);
    }

    #[DataProvider('types')]
    public function test_partial_form_recovery_is_server_persistent_versioned_and_private(string $type): void
    {
        [$user, $company] = $this->fixture();
        $id = (string) Str::uuid();
        $payload = $this->payload();
        $request = ['type' => $type, 'document_id' => null, 'payload' => $payload, 'expected_revision' => 0];
        $this->putJson('/document-drafts/'.$id, $request)->assertOk()->assertJsonPath('revision', 1)->assertJsonPath('payload.lines.0.description', "First line\nSecond line");
        $this->getJson('/document-drafts/'.$id)->assertOk()->assertJsonPath('payload.accounting.sales_category', 'Installation');
        $request['payload']['notes'] = 'Latest';
        $this->putJson('/document-drafts/'.$id, $request)->assertConflict();
        $request['expected_revision'] = 1;
        $this->putJson('/document-drafts/'.$id, $request)->assertOk()->assertJsonPath('revision', 2);
        $this->getJson('/document-drafts/'.$id)->assertOk()->assertJsonPath('payload.notes', 'Latest');
        self::assertSame(0, BusinessDocument::count());
        $other = User::create(['name' => 'Other', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Local123', 'status' => 'active']);
        $company->users()->attach($other->id);
        $role = $user->roles()->wherePivot('company_id', $company->id)->firstOrFail();
        $other->roles()->attach($role->id, ['company_id' => $company->id]);
        $this->actingAs($other)->withSession(['password_hash_web' => $other->password])->getJson('/document-drafts/'.$id)->assertNotFound();
        $this->putJson('/document-drafts/'.$id, $request)->assertNotFound();
    }

    public function test_completion_consumes_recovery_and_delayed_autosave_cannot_resurrect_it(): void
    {
        $this->fixture();
        $id = (string) Str::uuid();
        $payload = $this->payload();
        $request = ['type' => 'invoice', 'payload' => $payload, 'expected_revision' => 0];
        $this->putJson('/document-drafts/'.$id, $request)->assertOk();
        $this->post('/documents/invoice', $payload + ['draft_id' => $id, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1, BusinessDocument::count());
        self::assertNotNull(DocumentRecoveryDraft::findOrFail($id)->consumed_at);
        $this->putJson('/document-drafts/'.$id, $request)->assertGone();
        $this->postJson('/documents/invoice', $payload + ['draft_id' => $id, 'idempotency_key' => (string) Str::uuid()])->assertGone();
        self::assertSame(1, BusinessDocument::count());
    }

    public function test_save_before_first_debounce_reserves_consumed_draft(): void
    {
        $this->fixture();
        $id = (string) Str::uuid();
        $this->post('/documents/bill', $this->payload() + ['draft_id' => $id, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        self::assertNotNull(DocumentRecoveryDraft::findOrFail($id)->consumed_at);
    }

    public function test_incomplete_autosaves_preserve_empty_controls_and_intentional_whitespace(): void
    {
        $this->fixture();
        $id = (string) Str::uuid();
        $payload = $this->payload();
        $payload['notes'] = "  Unfinished notes\n\n";
        $payload['customer']['email'] = '';
        $payload['lines'][0]['description'] = "First line\n\n  indented line\n";
        $this->putJson('/document-drafts/'.$id, ['type' => 'invoice', 'payload' => $payload, 'expected_revision' => 0])
            ->assertOk()->assertJsonPath('payload.notes', $payload['notes'])->assertJsonPath('payload.customer.email', '')
            ->assertJsonPath('payload.lines.0.description', $payload['lines'][0]['description']);
        $this->getJson('/document-drafts/'.$id)->assertOk()->assertJsonPath('payload.notes', $payload['notes']);
    }

    public function test_multiple_drafts_and_companies_are_isolated_and_recoverable(): void
    {
        [$user, $company] = $this->fixture();
        $ids = [(string) Str::uuid(), (string) Str::uuid()];
        foreach ($ids as $id) {
            $this->putJson('/document-drafts/'.$id, ['type' => 'quote', 'payload' => $this->payload(), 'expected_revision' => 0])->assertOk();
        }
        $this->get('/documents/quote/create?draft_id='.$ids[0])->assertOk()->assertSee($ids[0]);
        $other = Company::create(['name' => 'Other tenant', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($other, $user);
        $this->withSession(['company_id' => $other->id])->getJson('/document-drafts/'.$ids[0])->assertNotFound();
    }

    public static function adjustments(): array
    {
        return [['percentage', '10', 3000, 27003, 2025, 29028], ['fixed', '100.00', 10000, 20003, 1500, 21503], ['none', '0', 0, 30003, 2250, 32253]];
    }

    #[DataProvider('adjustments')]
    public function test_document_discount_then_vat_allocate_exactly_to_ledger(string $mode, string $value, int $discount, int $net, int $tax, int $total): void
    {
        [$user, $company] = $this->fixture();
        $code = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->firstOrFail();
        $lines = array_fill(0, 3, ['description' => 'Synthetic', 'quantity' => '1', 'unit_price_minor' => 10001, 'tax_code_id' => $code->id, 'discount_rate' => '0.25']);
        $input = ['discount_type' => $mode, 'discount_value' => $value, 'tax_code_id' => $code->id, 'sales_category' => 'Services'];
        $data = ['type' => 'invoice', 'issue_date' => '2026-10-24', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => $lines, 'accounting' => $input];
        $document = app(DocumentService::class)->create($company->id, $data, $user->id);
        self::assertSame($discount, $document->metadata['document_adjustments']['discount_minor']);
        self::assertSame($net, $document->subtotal_minor);
        self::assertSame($tax, $document->tax_minor);
        self::assertSame($total, $document->total_minor);
        self::assertSame($net, (int) $document->lines->sum('subtotal_minor'));
        self::assertSame($tax, (int) $document->lines->sum('tax_minor'));
        self::assertSame($total, (int) $document->lines->sum('total_minor'));
        app(DocumentService::class)->post($document, $user->id);
        $income = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();
        self::assertSame($net, (int) DB::table('journal_lines')->where('account_id', $income->id)->sum('credit_minor'));
        $copy = app(DocumentService::class)->duplicate($document, $user->id);
        self::assertSame($total, $copy->total_minor);
        self::assertSame($input['sales_category'], $copy->metadata['document_adjustments']['input']['sales_category']);
    }

    public function test_legacy_per_line_accounting_remains_unchanged_without_explicit_document_configuration(): void
    {
        [$user, $company] = $this->fixture();
        $code = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->firstOrFail();
        $totals = app(DocumentService::class)->calculate($company->id, 'invoice', [['description' => 'Historical', 'quantity' => '1', 'unit_price_minor' => 10000, 'discount_rate' => '0.1', 'tax_code_id' => $code->id]], '2026-10-24');
        self::assertSame(9000, $totals['subtotal_minor']);
        self::assertSame(675, $totals['tax_minor']);
        self::assertArrayNotHasKey('document_adjustments', $totals);
    }

    public function test_long_multiline_description_survives_save_edit_and_recovery_migration_reapply(): void
    {
        $this->fixture();
        $payload = $this->payload();
        $payload['lines'][0]['description'] = rtrim(str_repeat("Multiline text\n", 35));
        $this->post('/documents/bill', $payload + ['idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $document = BusinessDocument::firstOrFail();
        self::assertSame($payload['lines'][0]['description'], $document->lines->first()->description);
        $this->get('/documents/view/'.$document->id.'/edit')->assertOk();
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        self::assertSame($payload['lines'][0]['description'], $document->fresh('lines')->lines->first()->description);
    }
}

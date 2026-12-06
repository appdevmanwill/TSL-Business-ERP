<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\DocumentStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentCompletionAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $total = 10000000): array
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 24)->startOfDay());
        $user = User::create(['name' => 'Synthetic Campaign Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Campaign Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        $document = app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'issue_date' => '2026-10-24', 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Buyer'],
            'lines' => [['description' => 'Synthetic service', 'quantity' => '1', 'unit_price_minor' => $total]]], $user->id);

        return [$user, $company, $document];
    }

    private function payload(Company $company, BusinessDocument $document, array $extra = []): array
    {
        return $extra + ['mode' => 'full', 'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'payment_date' => '2026-10-24', 'exchange_rate' => '1', 'expected_balance_minor' => $document->fresh()->balance_minor,
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    public static function percentages(): array
    {
        return [['0', 0], ['25', 2500000], ['40', 4000000], ['50', 5000000], ['75', 7500000], ['99', 9900000], ['100', 10000000]];
    }

    #[DataProvider('percentages')]
    public function test_percentage_payment_status_history_and_ledger_use_actual_receipt(string $percentage, int $paid): void
    {
        [$user, $company, $document] = $this->fixture();
        app(DocumentService::class)->post($document, $user->id);
        if ($paid > 0) {
            $this->post('/documents/view/'.$document->id.'/record-payment', $this->payload($company, $document, ['mode' => 'percentage', 'percentage' => $percentage]))
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $status = app(DocumentStatusService::class)->forDocument($document->fresh());
        self::assertSame($paid, $status['paid_minor']);
        self::assertSame(10000000 - $paid, $status['outstanding_minor']);
        self::assertSame(number_format((int) $percentage, 2, '.', ''), $status['paid_percentage']);
        self::assertSame(number_format(100 - (int) $percentage, 2, '.', ''), $status['outstanding_percentage']);
        self::assertCount($paid > 0 ? 1 : 0, $status['payment_history']);
        self::assertSame($paid, (int) Payment::sum('amount_minor'));
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->value('id');
        self::assertSame($paid, (int) DB::table('journal_lines')->where('account_id', $cash)->sum('debit_minor'));
        self::assertSame($paid === 10000000 ? 'paid' : 'posted', $document->fresh()->status);
        foreach (JournalEntry::with('lines')->get() as $entry) {
            self::assertSame((int) $entry->lines->sum('debit_minor'), (int) $entry->lines->sum('credit_minor'));
        }
    }

    public function test_manual_amount_multiple_percentage_payments_and_final_rounding_balance_preserve_history(): void
    {
        [$user, $company, $document] = $this->fixture(10001);
        app(DocumentService::class)->post($document, $user->id);
        $url = '/documents/view/'.$document->id.'/record-payment';
        $this->post($url, $this->payload($company, $document, ['mode' => 'manual', 'amount' => '35.00']))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $this->payload($company, $document, ['mode' => 'percentage', 'percentage' => '40']))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(2501, $document->fresh()->balance_minor);
        $this->post($url, $this->payload($company, $document))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame([3500, 4000, 2501], Payment::orderBy('id')->pluck('amount_minor')->all());
        self::assertSame(10001, (int) DB::table('payment_allocations')->sum('document_amount_minor'));
        self::assertSame('100.00', app(DocumentStatusService::class)->forDocument($document->fresh())['paid_percentage']);
        self::assertSame(0, $document->fresh()->metadata['base_balance_minor']);
    }

    public static function invalidPayments(): array
    {
        return [[['mode' => 'percentage', 'percentage' => '0']], [['mode' => 'percentage', 'percentage' => '101']],
            [['mode' => 'percentage', 'percentage' => '-1']], [['mode' => 'percentage', 'percentage' => '40.001']],
            [['mode' => 'manual', 'amount' => '0']], [['mode' => 'manual', 'amount' => '-1']],
            [['mode' => 'manual', 'amount' => '100000.01']], [['mode' => 'manual']]];
    }

    #[DataProvider('invalidPayments')]
    public function test_invalid_payment_never_changes_ledger_or_balance(array $extra): void
    {
        [$user, $company, $document] = $this->fixture();
        app(DocumentService::class)->post($document, $user->id);
        $this->postJson('/documents/view/'.$document->id.'/record-payment', $this->payload($company, $document, $extra))->assertUnprocessable();
        self::assertSame(0, Payment::count());
        self::assertSame(1, JournalEntry::count());
        self::assertSame(10000000, $document->fresh()->balance_minor);
    }

    public function test_percentage_payment_cannot_exceed_remaining_balance_and_unapproved_draft_is_not_implicitly_approved(): void
    {
        [$user, $company, $document] = $this->fixture();
        $url = '/documents/view/'.$document->id.'/record-payment';
        $this->postJson($url, $this->payload($company, $document))->assertUnprocessable();
        self::assertSame('draft', $document->fresh()->status);
        app(DocumentService::class)->post($document, $user->id);
        $this->post($url, $this->payload($company, $document, ['mode' => 'percentage', 'percentage' => '75']))->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, $this->payload($company, $document, ['mode' => 'percentage', 'percentage' => '40']))->assertUnprocessable();
        self::assertSame(2500000, $document->fresh()->balance_minor);
        self::assertSame(1, Payment::count());
    }

    public function test_full_payment_ignores_stale_inputs_from_other_payment_modes(): void
    {
        [$user, $company, $document] = $this->fixture();
        app(DocumentService::class)->post($document, $user->id);
        $this->post('/documents/view/'.$document->id.'/record-payment', $this->payload($company, $document, ['mode' => 'full', 'amount' => 'invalid', 'percentage' => '101']))
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(0, $document->fresh()->balance_minor);
        self::assertSame(10000000, (int) Payment::sum('amount_minor'));
    }

    public function test_a_one_minor_unit_residual_is_never_displayed_as_fully_paid_by_percentage_rounding(): void
    {
        [$user, $company, $document] = $this->fixture();
        app(DocumentService::class)->post($document, $user->id);
        $this->post('/documents/view/'.$document->id.'/record-payment', $this->payload($company, $document, ['mode' => 'manual', 'amount' => '99999.99']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $status = app(DocumentStatusService::class)->forDocument($document->fresh());
        self::assertSame('>99.99', $status['paid_percentage']);
        self::assertSame('<0.01', $status['outstanding_percentage']);
        self::assertSame(1, $status['outstanding_minor']);
        self::assertSame('posted', $document->fresh()->status);
    }

    public function test_sign_post_approve_are_independent_and_signature_snapshot_is_historical(): void
    {
        [$user, $company, $document] = $this->fixture();
        Storage::fake('local');
        $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $signatureImage = UploadedFile::fake()->image('owner.png', 100, 40);
        Storage::disk('local')->put($path, file_get_contents($signatureImage->getRealPath()));
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Original Signer', 'active' => true, 'authorized_user_id' => $user->id, 'signature_path' => $path]);
        $this->post('/documents/view/'.$document->id.'/approve', ['expected_revision' => $document->fresh()->draftRevision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('approved', $document->fresh()->status);
        self::assertNull($document->fresh()->signature_confirmation);
        self::assertSame(0, JournalEntry::count());
        $review = $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertOk()->json();
        $this->post('/documents/view/'.$document->id.'/sign', ['signatory_id' => $signatory->id, 'expected_signature_hash' => $review['hash'], 'facsimile_acknowledged' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('approved', $document->fresh()->status);
        self::assertSame(0, JournalEntry::count());
        $snapshot = $document->fresh()->presentation_snapshot;
        $confirmation = $document->fresh()->signature_confirmation;
        app(DocumentService::class)->post($document->fresh(), $user->id);
        self::assertSame('posted', $document->fresh()->status);
        self::assertSame($confirmation, $document->fresh()->signature_confirmation);
        self::assertSame($snapshot['signatories'], $document->fresh()->presentation_snapshot['signatories']);
        $signatory->update(['name' => 'Changed Signer', 'active' => false]);
        Storage::disk('local')->delete($path);
        self::assertSame($snapshot['signatories'], $document->fresh()->presentation_snapshot['signatories']);
        $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertUnprocessable();
        self::assertSame(0, Payment::count());
    }

    public function test_posting_an_unsigned_document_never_signs_it_and_signing_requires_an_image(): void
    {
        [$user, $company, $document] = $this->fixture();
        app(DocumentService::class)->post($document, $user->id);
        self::assertNull($document->fresh()->signature_confirmation);
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'No Image', 'active' => true, 'authorized_user_id' => $user->id]);
        $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertUnprocessable();
        self::assertNull($document->fresh()->signature_confirmation);
    }

    public function test_separate_sign_permission_can_sign_a_posted_document_without_reposting_or_approving(): void
    {
        [$user, $company, $document] = $this->fixture();
        app(DocumentService::class)->post($document, $user->id);
        $role = $user->roles()->wherePivot('company_id', $company->id)->firstOrFail();
        $role->permissions()->detach(Permission::whereIn('slug', ['documents.post', 'documents.approve', 'payments.post'])->pluck('id'));
        Storage::fake('local');
        $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $signatureImage = UploadedFile::fake()->image('signature.png', 100, 40);
        Storage::disk('local')->put($path, file_get_contents($signatureImage->getRealPath()));
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Authorised signer only', 'active' => true, 'authorized_user_id' => $user->id, 'signature_path' => $path]);
        $review = $this->postJson('/documents/view/'.$document->id.'/sign-review', ['signatory_id' => $signatory->id])->assertOk()->json();
        $this->post('/documents/view/'.$document->id.'/sign', ['signatory_id' => $signatory->id, 'expected_signature_hash' => $review['hash'],
            'facsimile_acknowledged' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('posted', $document->fresh()->status);
        self::assertSame(1, JournalEntry::count());
        self::assertSame(0, Payment::count());
        self::assertSame($user->id, $document->fresh()->signature_confirmation['user_id']);
    }

    public function test_legacy_quote_post_route_cannot_bypass_approval_permission(): void
    {
        [$user, $company, $document] = $this->fixture();
        $document->update(['type' => 'quote']);
        $user->roles()->wherePivot('company_id', $company->id)->firstOrFail()->permissions()->detach(Permission::where('slug', 'documents.approve')->value('id'));
        $this->postJson('/documents/view/'.$document->id.'/post')->assertForbidden();
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame(0, JournalEntry::count());
    }

    public function test_approval_is_tenant_scoped_for_a_member_of_both_companies(): void
    {
        [$user, $company, $document] = $this->fixture();
        $foreign = Company::create(['name' => 'Foreign campaign company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign, $user);
        $this->withSession(['company_id' => $foreign->id]);
        $this->postJson('/documents/view/'.$document->id.'/approve', ['expected_revision' => $document->fresh()->draftRevision(),
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertNotFound();
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame(0, JournalEntry::count());
    }

    public function test_permission_migration_is_repeatable_and_preserves_existing_posting_roles(): void
    {
        [$user, $company] = $this->fixture();
        $role = $user->roles()->wherePivot('company_id', $company->id)->firstOrFail();
        $role->permissions()->detach(Permission::whereIn('slug', ['documents.approve', 'documents.sign'])->pluck('id'));
        $migration = require database_path('migrations/2026_10_24_001100_document_action_permissions.php');
        $migration->up();
        $migration->up();
        self::assertTrue($user->hasPermission($company->id, 'documents.approve'));
        self::assertTrue($user->hasPermission($company->id, 'documents.sign'));
        self::assertSame(2, $role->permissions()->whereIn('slug', ['documents.approve', 'documents.sign'])->count());
    }
}

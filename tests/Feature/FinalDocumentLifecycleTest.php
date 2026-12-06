<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FinalDocumentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $type = 'invoice'): array
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 22)->startOfDay());
        $actor = User::create(['name' => 'Synthetic Lifecycle Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Lifecycle Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        $this->actingAs($actor)->withSession(['company_id' => $company->id]);
        $document = app(DocumentService::class)->create($company->id, ['type' => $type, 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'reference' => 'SYNTHETIC-PO', 'contact_mode' => 'manual', 'customer' => ['name' => 'Frozen Buyer'],
            'lines' => [['description' => 'Synthetic Service', 'quantity' => '1', 'unit_price_minor' => 10000]]], $actor->id);
        $document->refresh();
        $data = ['cash_account_id' => Account::where('company_id', $company->id)->where('subtype', 'cash')->value('id'), 'payment_date' => '2026-10-22',
            'exchange_rate' => '1', 'expected_balance_minor' => $document->total_minor, 'expected_revision' => $document->draftRevision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];

        return [$actor, $company, $document, $data];
    }

    public static function prospectives(): array
    {
        return [['quote'], ['proforma']];
    }

    #[DataProvider('prospectives')]
    public function test_conversion_is_unposted_preserves_source_and_posts_revenue_once_then_receipt_settles_ar(string $type): void
    {
        [$actor, $company, $source] = $this->fixture($type);
        $service = app(DocumentService::class);
        $service->post($source, $actor->id);
        self::assertSame(0, JournalEntry::count());
        $invoice = $service->convertToInvoice($source, $actor->id);
        self::assertSame('draft', $invoice->status);
        self::assertSame($source->id, $invoice->converted_from_document_id);
        self::assertSame($source->customer_snapshot, $invoice->customer_snapshot);
        self::assertSame('SYNTHETIC-PO', $invoice->reference);
        self::assertSame((string) $source->exchange_rate, (string) $invoice->exchange_rate);
        self::assertSame(0, JournalEntry::count());
        $this->get('/documents/view/'.$invoice->id)->assertOk()->assertSee('Pending Approval');
        try {
            $service->convertToInvoice($source, $actor->id);
            self::fail('Duplicate conversion accepted.');
        } catch (DomainException $e) {
            self::assertStringContainsString('linked invoice', $e->getMessage());
        }
        $service->post($invoice, $actor->id);
        $revenue = $this->revenue($company->id);
        self::assertSame(10000, $revenue);
        $this->post('/documents/view/'.$invoice->id.'/record-payment', ['mode' => 'full', 'cash_account_id' => Account::where('company_id', $company->id)->where('subtype', 'cash')->value('id'),
            'payment_date' => '2026-10-22', 'exchange_rate' => '1', 'expected_balance_minor' => 10000, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(0, $invoice->fresh()->balance_minor);
        self::assertSame($revenue, $this->revenue($company->id));
        self::assertSame(2, JournalEntry::count());
    }

    private function revenue(int $company): int
    {
        return (int) DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('accounts.company_id', $company)->where('accounts.type', 'income')->sum('credit_minor');
    }

    public function test_approval_is_idempotent_and_never_creates_a_payment_or_journal(): void
    {
        [, $company, $document, $data] = $this->fixture();
        $url = '/documents/view/'.$document->id.'/approve';
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $data)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        self::assertSame(0, Payment::count());
        self::assertSame(0, JournalEntry::count());
        self::assertSame('approved', $document->fresh()->status);
        self::assertSame(10000, $document->fresh()->balance_minor);
        self::assertNull($document->fresh()->signature_confirmation);
        self::assertSame(0, $this->revenue($company->id));
        self::assertSame(0, (int) DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('accounts.company_id', $company->id)->where('accounts.subtype', 'receivable')->sum(DB::raw('debit_minor-credit_minor')));
    }

    public function test_removed_combined_endpoint_cannot_approve_or_pay(): void
    {
        [$actor, , $document, $data] = $this->fixture();
        $snapshot = $document->presentation_snapshot;
        $this->postJson('/documents/view/'.$document->id.'/approve-payment', $data)->assertNotFound();
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame($snapshot, $document->fresh()->presentation_snapshot);
        self::assertSame(0, Payment::count());
        self::assertSame(0, JournalEntry::count());
    }

    public function test_same_timestamp_material_draft_change_requires_new_review(): void
    {
        [$actor, , $document, $data] = $this->fixture();
        $document->update(['reference' => 'CHANGED']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('changed since review');
        app(DocumentLifecycleService::class)->approve($document, $actor, $data['expected_revision']);
    }

    #[DataProvider('prospectives')]
    public function test_cancel_converted_draft_retains_evidence_and_releases_source_for_new_conversion(string $type): void
    {
        [$actor, , $source] = $this->fixture($type);
        app(DocumentService::class)->post($source, $actor->id);
        $invoice = app(DocumentService::class)->convertToInvoice($source, $actor->id);
        $this->post('/documents/view/'.$invoice->id.'/cancel', ['reason' => 'Synthetic customer requested replacement', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('cancelled', $invoice->fresh()->status);
        self::assertNull($invoice->fresh()->converted_from_document_id);
        self::assertSame($source->id, $invoice->fresh()->metadata['cancellation']['conversion_source_id']);
        self::assertSame(1, $invoice->lines()->count());
        $replacement = app(DocumentService::class)->convertToInvoice($source, $actor->id);
        self::assertNotSame($invoice->number, $replacement->number);
        self::assertSame($source->id, $replacement->converted_from_document_id);
        self::assertSame(0, JournalEntry::count());
    }

    public function test_posted_invoice_cannot_be_cancelled_or_deleted(): void
    {
        [$actor, , $document] = $this->fixture();
        app(DocumentService::class)->post($document, $actor->id);
        $this->postJson('/documents/view/'.$document->id.'/cancel', ['reason' => 'Not permitted to erase posting', 'confirmed' => true])->assertUnprocessable();
        self::assertSame('posted', $document->fresh()->status);
        self::assertSame(1, JournalEntry::count());
        $this->delete('/documents/view/'.$document->id)->assertMethodNotAllowed();
    }

    public function test_approval_has_its_own_permission_and_confirmation_and_does_not_require_payment_permission(): void
    {
        [$actor, $company, $document, $data] = $this->fixture();
        $this->postJson('/documents/view/'.$document->id.'/approve', array_replace($data, ['confirmed' => false]))->assertUnprocessable();
        $actor->roles()->wherePivot('company_id', $company->id)->first()->permissions()->detach(Permission::where('slug', 'payments.post')->value('id'));
        $this->postJson('/documents/view/'.$document->id.'/approve', $data)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('approved', $document->fresh()->status);
        self::assertSame(0, JournalEntry::count());
    }

    public function test_approval_permission_cannot_be_replaced_by_posting_permission(): void
    {
        [$actor, $company, $document, $data] = $this->fixture();
        $actor->roles()->wherePivot('company_id', $company->id)->first()->permissions()->detach(Permission::where('slug', 'documents.approve')->value('id'));
        $this->postJson('/documents/view/'.$document->id.'/approve', $data)->assertForbidden();
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame(0, Payment::count());
        self::assertSame(0, JournalEntry::count());
    }
}

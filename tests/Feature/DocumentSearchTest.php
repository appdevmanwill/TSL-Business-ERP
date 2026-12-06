<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Permission;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentSearchService;
use App\Services\DocumentService;
use App\Services\DocumentStatusService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DocumentSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 22)->startOfDay());
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic Search Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => 'synthetic-local-only', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Search Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);

        return [$user, $company];
    }

    private function document(Company $company, array $overrides = []): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, array_replace([
            'type' => 'invoice', 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Saved Buyer', 'email' => 'saved@example.test'],
            'issue_date' => '2026-10-01', 'due_date' => '2026-10-30', 'currency' => 'NGN', 'exchange_rate' => '1',
            'reference' => 'PO-SYNTHETIC', 'lines' => [['description' => 'Synthetic search service', 'quantity' => '1', 'unit_price_minor' => 10000]],
        ], $overrides));
    }

    private function search(Company $company, array $filters = [], string $type = 'invoice'): array
    {
        return app(DocumentSearchService::class)->search($company, $type, $filters);
    }

    private function pay(Company $company, BusinessDocument $document, int $minor): void
    {
        app(PaymentService::class)->post($company->id, ['direction' => $document->type === 'bill' ? 'payment' : 'receipt',
            'payment_date' => '2026-10-22', 'currency' => $document->currency, 'exchange_rate' => $document->exchange_rate,
            'amount_minor' => $minor, 'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'allocations' => [['document_id' => $document->id, 'document_amount_minor' => $minor, 'payment_amount_minor' => $minor]]]);
    }

    public function test_document_search_route_is_permission_controlled_and_returns_calendar_strings(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company);
        $this->get('/documents/invoice')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Documents/Index')
            ->where('documents.data.0.id', $document->id)->where('documents.data.0.issue_date', '2026-10-01')
            ->where('documents.data.0.due_date', '2026-10-30')->where('documents.data.0.display_status.key', 'draft')
            ->where('filters.document_type', 'invoice')->where('today', '2026-10-22')
            ->missing('documents.data.0.metadata')->missing('documents.data.0.presentation_snapshot')->missing('documents.data.0.presentation'));
        $permission = Permission::where('slug', 'documents.view')->firstOrFail();
        $user->roles()->wherePivot('company_id', $company->id)->firstOrFail()->permissions()->detach($permission->id);
        $this->get('/documents/invoice?q=Synthetic')->assertForbidden();
    }

    public function test_number_customer_title_and_reference_filters_use_saved_document_data(): void
    {
        [$user, $company] = $this->fixture();
        $document = $this->document($company, ['presentation' => ['title' => 'Equipment mobilisation']]);
        $this->document($company, ['customer' => ['name' => 'Different Buyer'], 'reference' => 'Different PO']);
        foreach ([['number' => $document->number], ['customer' => 'saved@example.test'], ['customer' => 'Synthetic Saved'],
            ['title' => 'mobilisation'], ['reference' => 'PO-SYNTHETIC', 'title' => 'Equipment'], ['q' => 'Equipment']] as $filters) {
            $result = $this->search($company, $filters);
            self::assertSame([$document->id], $result['documents']->pluck('id')->all());
        }
        self::assertSame('Synthetic Saved Buyer', $this->search($company, ['number' => $document->number])['documents'][0]['customer_snapshot']['name']);
    }

    public function test_contact_lookup_is_company_scoped_and_snapshot_survives_changed_master(): void
    {
        [$user, $company] = $this->fixture();
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Original Master Buyer', 'email' => 'original@example.test']);
        $document = $this->document($company, ['contact_mode' => 'existing', 'contact_id' => $contact->id]);
        $contact->update(['name' => 'Renamed Master Buyer']);
        foreach (['Original Master Buyer', 'Renamed Master Buyer'] as $term) {
            self::assertSame([$document->id], $this->search($company, ['q' => $term])['documents']->pluck('id')->all());
        }
        $row = $this->search($company)['documents'][0];
        self::assertSame('Original Master Buyer', $row['customer_snapshot']['name']);
        self::assertSame('Renamed Master Buyer', $row['contact']['name']);
    }

    public function test_search_wildcards_are_literal_and_never_bypass_tenant_scope(): void
    {
        [$user, $company] = $this->fixture();
        $literal = $this->document($company, ['reference' => '100%_!done']);
        $this->document($company, ['reference' => '100 percent done']);
        $foreign = Company::create(['name' => 'Foreign Company', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($foreign);
        $this->document($foreign, ['reference' => '100%_!done', 'customer' => ['name' => 'Secret Foreign Buyer']]);
        self::assertSame([$literal->id], $this->search($company, ['q' => '%_!'])['documents']->pluck('id')->all());
        self::assertSame(0, $this->search($company, ['q' => 'Secret Foreign', 'document_type' => 'all'])['documents']->total());
        self::assertSame(2, $this->search($company, ['document_type' => 'all'])['documents']->total());
    }

    public function test_issue_due_amount_currency_and_type_ranges_are_inclusive(): void
    {
        [$user, $company] = $this->fixture();
        $selected = $this->document($company, ['currency' => 'USD', 'exchange_rate' => '1500', 'type' => 'quote']);
        $this->document($company, ['issue_date' => '2026-09-30', 'due_date' => '2026-10-29']);
        $result = $this->search($company, ['document_type' => 'all', 'issue_from' => '2026-10-01', 'issue_to' => '2026-10-01',
            'due_from' => '2026-10-30', 'due_to' => '2026-10-30', 'currency' => 'USD', 'total_min' => '100.00', 'total_max' => '100.00']);
        self::assertSame([$selected->id], $result['documents']->pluck('id')->all());
        self::assertSame(0, $this->search($company, ['currency' => 'USD'])['documents']->total());
        self::assertSame(1, $this->search($company, ['document_type' => 'quote'])['documents']->total());
        self::assertSame(['NGN', 'USD'], $result['currencyOptions']->all());
        self::assertSame(1, $this->search($company, ['issue_to' => '2026-09-30'])['documents']->total());
        self::assertSame(1, $this->search($company, ['due_to' => '2026-10-29'])['documents']->total());
    }

    public function test_validation_rejects_unknown_status_currency_dates_and_reversed_amounts(): void
    {
        [$user, $company] = $this->fixture();
        foreach ([['status' => 'sent'], ['currency' => 'XXX'], ['issue_from' => 'tomorrow'], ['due_from' => '2026-10-30', 'due_to' => '2026-10-01'],
            ['total_min' => '100.00', 'total_max' => '99.99'], ['q' => str_repeat('a', 121)]] as $filters) {
            try {
                $this->search($company, $filters);
                self::fail('Invalid document filters were accepted.');
            } catch (ValidationException $exception) {
                self::assertNotEmpty($exception->errors());
            }
        }
    }

    public function test_server_pagination_is_stable_and_preserves_filters_in_links(): void
    {
        [$user, $company] = $this->fixture();
        for ($i = 0; $i < 32; $i++) {
            $this->document($company, ['reference' => 'PAGINATED']);
        }
        $this->get('/documents/invoice?q=PAGINATED&status=draft')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('documents.data', 30)->where('documents.total', 32)->where('filters.q', 'PAGINATED')
            ->where('documents.data.0.id', BusinessDocument::max('id'))
            ->where('documents.next_page_url', fn ($url) => str_contains($url, 'q=PAGINATED') && str_contains($url, 'status=draft') && str_contains($url, 'page=2')));
        $this->get('/documents/invoice?q=PAGINATED&status=draft&page=2')->assertOk()->assertInertia(fn (Assert $page) => $page->has('documents.data', 2));
        $this->get('/documents/invoice')->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.q', '')->where('filters.status', ''));
    }

    public function test_primary_status_filters_match_draft_approval_conversion_payment_and_overdue_facts(): void
    {
        [$user, $company] = $this->fixture();
        $service = app(DocumentService::class);
        $draft = $this->document($company, ['due_date' => '2026-10-02']);
        $approved = $service->post($this->document($company, ['type' => 'quote']), $user->id);
        $converted = $service->post($this->document($company, ['type' => 'proforma']), $user->id);
        $service->convertToInvoice($converted, $user->id);
        $outstanding = $service->post($this->document($company), $user->id);
        $partial = $service->post($this->document($company), $user->id);
        $this->pay($company, $partial, 2500);
        $paid = $service->post($this->document($company), $user->id);
        $this->pay($company, $paid, 10000);
        $overdue = $service->post($this->document($company, ['due_date' => '2026-10-21']), $user->id);
        $this->pay($company, $overdue, 1000);
        foreach (['approved' => $approved, 'converted' => $converted, 'outstanding' => $outstanding, 'partially_paid' => $partial, 'paid' => $paid, 'overdue' => $overdue] as $key => $document) {
            $rows = $this->search($company, ['document_type' => 'all', 'status' => $key])['documents'];
            self::assertSame([$document->id], $rows->pluck('id')->all(), $key);
            self::assertSame($key, $rows[0]['display_status']['key']);
        }
        self::assertSame('draft', app(DocumentStatusService::class)->forDocument($draft)['key']);
        self::assertSame([['key' => 'partially_paid', 'label' => 'Partially paid']], app(DocumentStatusService::class)->forDocument($overdue)['secondary']);
        self::assertArrayNotHasKey('sent', DocumentStatusService::OPTIONS);
    }

    public function test_credit_status_distinguishes_fully_credited_from_paid_and_partially_credited(): void
    {
        [$user, $company] = $this->fixture();
        $service = app(DocumentService::class);
        $full = $service->post($this->document($company), $user->id);
        $credit = $service->post($this->document($company, ['type' => 'sales_credit', 'source_document_id' => $full->id]), $user->id);
        $partial = $service->post($this->document($company), $user->id);
        $service->post($this->document($company, ['type' => 'sales_credit', 'source_document_id' => $partial->id,
            'lines' => [['description' => 'Partial synthetic credit', 'quantity' => '1', 'unit_price_minor' => 3000]]]), $user->id);
        self::assertSame('credited', app(DocumentStatusService::class)->forDocument($full)['key']);
        self::assertSame('credited', app(DocumentStatusService::class)->forDocument($credit)['key']);
        self::assertSame('outstanding', app(DocumentStatusService::class)->forDocument($partial)['key']);
        self::assertSame([['key' => 'credit_applied', 'label' => 'Credit applied']], app(DocumentStatusService::class)->forDocument($partial)['secondary']);
        self::assertSame(0, $this->search($company, ['status' => 'paid'])['documents']->total());
        self::assertSame([$full->id], $this->search($company, ['status' => 'credited'])['documents']->pluck('id')->all());
        self::assertSame(3, $this->search($company, ['status' => 'credited', 'document_type' => 'all'])['documents']->total());
    }

    public function test_company_local_day_and_nonfinancial_documents_cannot_be_falsely_overdue(): void
    {
        [$user, $company] = $this->fixture();
        $this->travelTo(CarbonImmutable::parse('2026-10-21 23:30:00', 'UTC'));
        $invoice = app(DocumentService::class)->post($this->document($company, ['due_date' => '2026-10-21']), $user->id);
        app(DocumentService::class)->post($this->document($company, ['type' => 'quote', 'due_date' => '2026-10-01']), $user->id);
        $result = $this->search($company, ['status' => 'overdue', 'document_type' => 'all']);
        self::assertSame('2026-10-22', $result['today']);
        self::assertSame([$invoice->id], $result['documents']->pluck('id')->all());
    }

    public function test_legacy_documents_use_default_title_and_current_contact_without_snapshot(): void
    {
        [$user, $company] = $this->fixture();
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Legacy Synthetic Buyer']);
        $document = $this->document($company, ['type' => 'quote', 'contact_mode' => 'existing', 'contact_id' => $contact->id]);
        $document->update(['presentation' => null, 'presentation_snapshot' => null, 'customer_snapshot' => null]);
        $result = $this->search($company, ['title' => 'Quotation', 'customer' => 'Legacy Synthetic'], 'quote');
        self::assertSame([$document->id], $result['documents']->pluck('id')->all());
        self::assertSame('Quotation', $result['documents'][0]['title']);
        self::assertSame('Legacy Synthetic Buyer', $result['documents'][0]['contact']['name']);
    }
}

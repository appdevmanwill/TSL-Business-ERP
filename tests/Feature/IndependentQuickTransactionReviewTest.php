<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\IntakeItem;
use App\Models\JournalEntry;
use App\Models\QuickTransaction;
use App\Models\User;
use App\Services\IntakeService;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class IndependentQuickTransactionReviewTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const SETTINGS = '/admin/settings/finance/transaction-review';

    private function member(Company $company, User $owner, array $permissions): User
    {
        $role = app(RoleManagementService::class)->save($company, $owner, [
            'name' => 'Synthetic transaction role', 'slug' => 'review_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true,
        ]);
        $member = User::create(['name' => 'Synthetic finance user', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($member->id, ['status' => 'active']);
        app(RoleManagementService::class)->assign($company, $owner, $member, [$role->id]);

        return $member;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function expense(Company $company): array
    {
        return ['type' => 'expense', 'transaction_date' => $company->localNow()->toDateString(),
            'currency' => 'NGN', 'exchange_rate' => '1', 'amount' => '143.20', 'description' => 'Synthetic expense',
            'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'category_account_id' => Account::where('company_id', $company->id)->where('code', '6000')->value('id'),
        ];
    }

    private function enableReview(): void
    {
        $this->put(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_owner_can_require_review_without_changing_document_policy_or_existing_postings(): void
    {
        [$company, $owner] = $this->companyFixture();
        $manager = $this->member($company, $owner, ['settings.manage', 'accounting.manage', 'accounting.view']);
        $this->post('/transactions', $this->expense($company))->assertRedirect()->assertSessionHasNoErrors();
        $posted = QuickTransaction::sole();
        $this->assertSame('posted', $posted->status);
        $originalJournal = JournalEntry::sole()->getAttributes();

        $this->useAccount($company, $manager);
        $this->get('/admin/settings/finance')->assertInertia(fn ($page) => $page
            ->where('transactionReview.enabled', false)->where('transactionReview.can_manage', false));
        $this->putJson(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertForbidden();
        $this->useAccount($company, $owner);
        $this->putJson(self::SETTINGS, ['enabled' => true, 'confirmed' => false])->assertUnprocessable();
        $this->enableReview();
        $this->get('/admin/settings/finance')->assertInertia(fn ($page) => $page
            ->where('transactionReview.enabled', true)->where('transactionReview.can_manage', true)
            ->where('documentApproval.enabled', false));
        $this->postJson('/transactions', $this->expense($company))->assertUnprocessable();
        $this->assertDatabaseCount('quick_transactions', 1);
        $this->assertSame($originalJournal, JournalEntry::sole()->getAttributes());
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'transaction.review_policy_changed', 'user_id' => $owner->id]);

        [$other] = $this->companyFixture();
        $this->get('/transactions')->assertInertia(fn ($page) => $page->where('reviewRequired', false));
        $this->assertDatabaseMissing('settings', ['company_id' => $other->id, 'key' => 'independent_transaction_posting']);
    }

    public function test_draft_queue_separates_preparation_from_posting_and_reviews_the_current_evidence(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $maker = $this->member($company, $owner, ['transactions.view', 'transactions.prepare']);
        $reviewer = $this->member($company, $owner, ['transactions.view', 'transactions.post']);
        $evidenceContributor = $this->member($company, $owner, ['transactions.view', 'transactions.post']);
        $this->enableReview();
        $this->post('/transactions/drafts', $this->expense($company))->assertRedirect()->assertSessionHasNoErrors();
        $ownerDraft = QuickTransaction::sole();
        $this->postJson("/transactions/{$ownerDraft->id}/post", ['confirmed' => true, 'expected_revision' => $ownerDraft->revision()])->assertForbidden();

        $this->useAccount($company, $maker);
        $data = array_merge($this->expense($company), ['idempotency_key' => (string) Str::uuid()]);
        $this->postJson('/transactions', $data)->assertForbidden();
        $this->post('/transactions/drafts', $data)->assertRedirect()->assertSessionHasNoErrors();
        $draft = QuickTransaction::where('created_by', $maker->id)->sole();
        $this->post('/transactions/drafts', $data)->assertRedirect('/transactions/'.$draft->id)->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->posted_at);
        $this->assertDatabaseCount('journal_entries', 0);
        $path = "/transactions/{$draft->id}";
        $this->get($path)->assertInertia(fn ($page) => $page->where('reviewAccess.can_post', false)->where('canUploadEvidence', true));
        $this->postJson($path.'/post', ['confirmed' => true, 'expected_revision' => $draft->revision()])->assertForbidden();
        $this->postJson("/attachments/transactions/{$ownerDraft->id}", ['file' => UploadedFile::fake()->createWithContent('other.txt', 'Synthetic receipt')])->assertForbidden();

        $this->useAccount($company, $reviewer);
        $this->get('/transactions?status=draft')->assertInertia(fn ($page) => $page
            ->where('filters.status', 'draft')->where('reviewRequired', true)->has('transactions.data', 2));
        $this->postJson('/transactions/drafts', $this->expense($company))->assertForbidden();
        $stale = $this->get($path)->assertInertia(fn ($page) => $page->where('reviewAccess.can_post', true))->viewData('page')['props']['revision'];
        $this->useAccount($company, $maker);
        $this->postJson("/attachments/transactions/{$draft->id}", ['file' => UploadedFile::fake()->createWithContent('receipt.txt', 'Synthetic receipt for NGN 143.20')])->assertCreated();

        $this->useAccount($company, $evidenceContributor);
        $this->postJson("/attachments/transactions/{$draft->id}", ['file' => UploadedFile::fake()->createWithContent('support.txt', 'Synthetic supporting invoice')])->assertCreated();
        $this->postJson($path.'/post', ['confirmed' => true, 'expected_revision' => $draft->revision()])->assertForbidden();

        $this->useAccount($company, $reviewer);
        $this->postJson($path.'/post', ['confirmed' => true, 'expected_revision' => $stale])->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 0);
        $current = $this->get($path)->assertInertia(fn ($page) => $page->has('transaction.attachments', 2)
            ->where('transaction.cash_account.id', $data['cash_account_id']))->viewData('page')['props']['revision'];
        $this->assertNotSame($stale, $current);
        $input = ['confirmed' => true, 'expected_revision' => $current, 'idempotency_key' => (string) Str::uuid()];
        $this->post($path.'/post', $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path.'/post', $input)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertDatabaseHas('journal_entries', ['source_type' => 'quick_transaction', 'source_id' => $draft->id, 'posted_by' => $reviewer->id]);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame(14320, $draft->fresh()->total_minor);
        $this->assertSame(14320, (int) JournalEntry::sole()->lines()->sum('debit_minor'));
        $this->assertSame(14320, (int) JournalEntry::sole()->lines()->sum('credit_minor'));
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'transaction.independently_reviewed', 'user_id' => $reviewer->id, 'auditable_id' => $draft->id]);
        $this->get('/transactions?status=draft')->assertInertia(fn ($page) => $page->has('transactions.data', 1));

        $this->useAccount($company, $maker);
        $this->postJson("/attachments/transactions/{$draft->id}", ['file' => UploadedFile::fake()->createWithContent('late.txt', 'Synthetic late receipt')])->assertForbidden();
        $this->assertSame($maker->id, $draft->fresh()->created_by);
    }

    public function test_intake_source_uploader_editor_and_draft_creator_cannot_post_their_own_work(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $editor = $this->member($company, $owner, ['intake.review', 'transactions.view', 'transactions.post']);
        $preparer = $this->member($company, $owner, ['intake.review', 'transactions.view', 'transactions.prepare', 'transactions.post']);
        $reviewer = $this->member($company, $owner, ['transactions.view', 'transactions.post']);
        $this->enableReview();
        $service = app(IntakeService::class);
        $data = $this->expense($company);
        $service->capture($company, $owner, [UploadedFile::fake()->createWithContent('receipt.txt', "Synthetic Supplier\nInvoice: SQR-001\nDate: {$data['transaction_date']}\nNGN\nSubtotal: 143.20\nTax: 0.00\nTotal: 143.20")], 'expense');
        $item = IntakeItem::sole();
        $item = $service->save($item, $editor, ['revision' => $item->revision, 'included' => true, 'mode' => 'expense',
            'fields' => array_merge($item->fields, ['description' => $data['description'], 'date' => $data['transaction_date'],
                'cash_account_id' => $data['cash_account_id'], 'category_account_id' => $data['category_account_id'],
                'exchange_rate' => '1', 'lines' => [['description' => 'Reviewed source', 'quantity' => '1', 'unit_price' => '143.20']]])]);
        $approval = ['revision' => $item->revision, 'confirmed' => true];
        $this->useAccount($company, $editor);
        $this->postJson("/intake/{$item->id}/approve", $approval)->assertForbidden();
        $this->useAccount($company, $preparer);
        $this->post("/intake/{$item->id}/approve", $approval)->assertRedirect()->assertSessionHasNoErrors();
        $draft = QuickTransaction::sole();
        $this->assertSame($item->id, $draft->metadata['intake_item']);
        $this->assertSame(1, $draft->attachments()->count());
        $post = ['confirmed' => true, 'expected_revision' => $draft->revision()];
        foreach ([$owner, $editor, $preparer] as $actor) {
            $this->useAccount($company, $actor);
            $this->get("/transactions/{$draft->id}")->assertInertia(fn ($page) => $page->where('reviewAccess.can_post', false));
            $this->postJson("/transactions/{$draft->id}/post", $post)->assertForbidden();
        }
        $this->assertDatabaseCount('journal_entries', 0);
        $this->useAccount($company, $reviewer);
        $this->post("/transactions/{$draft->id}/post", $post)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('posted', $draft->fresh()->status);
        $this->assertSame($reviewer->id, JournalEntry::sole()->posted_by);
        $this->assertSame($reviewer->id, AuditEvent::where('event', 'transaction.independently_reviewed')->sole()->user_id);
    }

    public function test_draft_with_imported_values_but_no_preparation_history_cannot_be_released(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, ['transactions.view', 'transactions.post']);
        $this->enableReview();
        $data = $this->expense($company);
        unset($data['amount']);
        $draft = QuickTransaction::create($data + ['company_id' => $company->id, 'created_by' => $owner->id,
            'transaction_no' => 'IMP-SYNTHETIC', 'status' => 'draft', 'subtotal_minor' => 14320, 'total_minor' => 14320,
            'tax_minor' => 0]);

        $this->useAccount($company, $reviewer);
        $page = $this->get('/transactions/'.$draft->id)->assertInertia(fn ($page) => $page->where('reviewAccess.can_post', false)
            ->where('reviewAccess.blocker', 'This draft has no verified preparation history. Ask Finance to prepare a replacement before posting.'));
        $revision = $page->viewData('page')['props']['revision'];
        $this->postJson('/transactions/'.$draft->id.'/post', ['confirmed' => true, 'expected_revision' => $revision])->assertForbidden();
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 0);
    }
}

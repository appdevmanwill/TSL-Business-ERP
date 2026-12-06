<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingActionRequest;
use App\Models\AccountingPeriod;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\QuickTransaction;
use App\Models\User;
use App\Services\CloseService;
use App\Services\JournalService;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class IndependentAccountingActionReviewTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const POLICY = '/admin/settings/finance/accounting-action-review';

    private const QUEUE = '/accounting/action-review';

    private const JOURNAL = ['accounting.view', 'journals.post', 'accounting.actions.approve'];

    private const QUICK = ['transactions.view', 'transactions.reverse', 'accounting.actions.approve'];

    private const PERIOD = ['periods.manage', 'periods.lock', 'accounting.actions.approve'];

    private function member(Company $company, User $owner, array $permissions): User
    {
        $role = app(RoleManagementService::class)->save($company, $owner, [
            'name' => 'Synthetic accounting reviewer', 'slug' => 'action_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true,
        ]);
        $actor = User::create(['name' => 'Synthetic accounting user', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        app(RoleManagementService::class)->assign($company, $owner, $actor, [$role->id]);

        return $actor;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function policy(bool $enabled): void
    {
        $this->put(self::POLICY, ['enabled' => $enabled, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }

    private function journal(Company $company, User $actor): JournalEntry
    {
        return app(JournalService::class)->post($company->id, $company->localNow()->toDateString(), 'Synthetic ledger correction source', [
            ['account_id' => $this->account($company, '6000'), 'debit_minor' => 35500, 'credit_minor' => 0],
            ['account_id' => $this->account($company, '1000'), 'debit_minor' => 0, 'credit_minor' => 35500],
        ], 'manual_journal', userId: $actor->id);
    }

    private function approval(AccountingActionRequest $item): array
    {
        return ['expected_revision' => $item->revision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function closePeriod(Company $company, User $actor): AccountingPeriod
    {
        $today = $company->localNow()->toDateString();
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)->sole();
        $service = app(CloseService::class);
        foreach (array_keys(CloseService::ITEMS) as $item) {
            $service->checklist($period, $item, true, $actor->id, 'Synthetic close workpaper reviewed');
        }
        $service->lock($period, $actor->id);

        return $period->fresh();
    }

    public function test_journal_reversal_requires_scoped_independent_approval_and_posts_only_the_opposite_entry(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, self::JOURNAL);
        $wrongScope = $this->member($company, $owner, self::PERIOD);
        $manager = $this->member($company, $owner, ['settings.manage', 'accounting.manage']);
        $journal = $this->journal($company, $owner);
        $original = $journal->fresh()->getAttributes();
        $data = ['date' => $company->localNow()->toDateString(), 'reason' => 'Documented synthetic duplicate'];

        $this->useAccount($company, $manager);
        $this->putJson(self::POLICY, ['enabled' => true, 'confirmed' => true])->assertForbidden();
        $this->useAccount($company, $owner);
        $this->policy(true);
        $this->assertDatabaseHas('audit_events', ['event' => 'accounting.action_review_policy_changed', 'user_id' => $owner->id]);
        try {
            app(JournalService::class)->reverse($journal, $data['date'], $data['reason'], $owner->id);
            $this->fail('The service reversed a journal without independent review.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('independent approval', $error->getMessage());
        }

        $this->post('/accounting/journals/'.$journal->id.'/reverse', $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $review = AccountingActionRequest::sole();
        $this->assertSame('pending', $review->status);
        $this->assertSame(35500, $review->snapshot['debit_minor']);
        $this->assertCount(2, $review->snapshot['lines']);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->component('Accounting/ActionReview')
            ->where('reviews.data.0.can_approve', false)->where('reviews.data.0.can_withdraw', true));
        $path = self::QUEUE.'/'.$review->id.'/approve';
        $input = $this->approval($review);
        $this->postJson($path, $input)->assertForbidden();

        $this->useAccount($company, $wrongScope);
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->has('reviews.data', 0));
        $this->postJson($path, $input)->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->where('reviews.data.0.can_approve', true));
        $this->postJson($path, array_replace($input, ['expected_revision' => str_repeat('1', 64)]))->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 1);
        $this->from(self::QUEUE)->post($path, $input)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $this->post($path, $input)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');

        $reversal = $journal->reversal()->sole();
        foreach ($journal->lines as $line) {
            $new = $reversal->lines()->where('account_id', $line->account_id)->sole();
            $this->assertSame($line->debit_minor, $new->credit_minor);
            $this->assertSame($line->credit_minor, $new->debit_minor);
        }
        $this->assertSame($original, $journal->fresh()->getAttributes());
        $this->assertSame($reviewer->id, $reversal->posted_by);
        $this->assertSame($reversal->id, $review->fresh()->result_id);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseHas('audit_events', ['event' => 'accounting.action_approved', 'auditable_id' => $review->id, 'user_id' => $reviewer->id]);
    }

    public function test_existing_pending_transaction_review_survives_policy_changes_and_an_independent_decline(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, self::QUICK);
        $date = $company->localNow()->toDateString();
        $this->post('/transactions', ['type' => 'expense', 'transaction_date' => $date, 'currency' => 'NGN', 'exchange_rate' => '1',
            'amount' => '35.00', 'description' => 'Synthetic correction expense',
            'cash_account_id' => $this->account($company, '1000'), 'category_account_id' => $this->account($company, '6000')])->assertSessionHasNoErrors();
        $transaction = QuickTransaction::sole();
        $original = $transaction->getAttributes();
        $path = '/transactions/'.$transaction->id.'/reverse';
        $data = ['confirmed' => true, 'date' => $date, 'reason' => 'Synthetic expense was duplicated'];
        $this->policy(true);
        $this->post($path, $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $first = AccountingActionRequest::sole();
        $this->post($path, $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('accounting_action_requests', 1);
        $this->policy(false);
        $this->postJson($path, $data)->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 1);

        $this->useAccount($company, $reviewer);
        $this->from(self::QUEUE)->post(self::QUEUE.'/'.$first->id.'/decline', ['expected_revision' => $first->revision(),
            'reason' => 'The supporting receipt must be checked again'])->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $this->assertSame('declined', $first->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->useAccount($company, $owner);
        $this->postJson($path, $data + ['request_review' => true])->assertUnprocessable();
        $this->policy(true);
        $this->post($path, array_replace($data, ['reason' => 'Duplicate confirmed against receipt']))->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $second = AccountingActionRequest::where('status', 'pending')->sole();
        $this->assertNotSame($first->id, $second->id);
        $this->useAccount($company, $reviewer);
        $this->post(self::QUEUE.'/'.$second->id.'/approve', $this->approval($second))->assertRedirect()->assertSessionHasNoErrors();
        $audit = AuditEvent::where('event', 'transaction.reversed')->sole();
        $reversal = JournalEntry::findOrFail($audit->after['reversal_journal_id']);
        $this->assertSame('quick_transaction_reversal', $reversal->source_type);
        $this->assertSame($transaction->id, $reversal->source_id);
        $this->assertSame($reviewer->id, $reversal->posted_by);
        $this->assertSame(3500, (int) $reversal->lines()->sum('debit_minor'));
        $this->assertSame($original, $transaction->fresh()->getAttributes());
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_period_stays_locked_until_approved_and_original_close_evidence_remains_in_history(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, self::PERIOD);
        $period = $this->closePeriod($company, $owner);
        $this->policy(true);
        $path = '/accounting/close/'.$period->id.'/reopen';
        $this->postJson($path, [])->assertUnprocessable();
        $this->post($path, ['confirmed' => true, 'reason' => 'Finance must record a documented adjustment'])
            ->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $request = AccountingActionRequest::sole();
        $this->assertSame('locked', $period->fresh()->status);
        $this->assertSame(9, $period->checklist()->where('completed', true)->count());
        $this->assertDatabaseMissing('audit_events', ['event' => 'period.reopened']);
        $this->postJson(self::QUEUE.'/'.$request->id.'/approve', $this->approval($request))->assertForbidden();

        [$other] = $this->companyFixture();
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->has('reviews.data', 0));
        $this->postJson(self::QUEUE.'/'.$request->id.'/approve', $this->approval($request))->assertNotFound();
        $this->assertNotSame($other->id, $company->id);
        $this->useAccount($company, $reviewer);
        $this->post(self::QUEUE.'/'.$request->id.'/approve', $this->approval($request))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('open', $period->fresh()->status);
        $this->assertNull($period->fresh()->locked_by);
        $this->assertSame(0, $period->checklist()->where('completed', true)->count());
        $history = AuditEvent::where('event', 'period.reopened')->sole();
        $this->assertSame($reviewer->id, $history->user_id);
        $this->assertCount(9, $history->metadata['previous_checklist']);
        $this->assertSame('Synthetic close workpaper reviewed', $history->metadata['previous_checklist'][0]['evidence']);
        $this->assertSame($period->id, $request->fresh()->result_id);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_closing_the_fiscal_year_prevents_applying_a_pending_reopen(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, self::PERIOD);
        $period = $this->closePeriod($company, $owner);
        $this->policy(true);
        $this->post('/accounting/close/'.$period->id.'/reopen', ['confirmed' => true, 'reason' => 'Check reopened balance adjustment'])
            ->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $request = AccountingActionRequest::sole();
        FiscalYear::findOrFail($period->fiscal_year_id)->update(['status' => 'closed']);

        $this->useAccount($company, $reviewer);
        $this->postJson(self::QUEUE.'/'.$request->id.'/approve', $this->approval($request))->assertUnprocessable();
        $this->assertSame('locked', $period->fresh()->status);
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertDatabaseMissing('audit_events', ['event' => 'period.reopened']);
        $this->post(self::QUEUE.'/'.$request->id.'/decline', ['expected_revision' => $request->revision(),
            'reason' => 'Annual close completed before this request was approved'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('declined', $request->fresh()->status);
    }
}

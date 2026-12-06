<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AuditEvent;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\NumberSequence;
use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\User;
use App\Services\CloseService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class IndependentPaymentReviewTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const POLICY = '/admin/settings/finance/payment-review';

    private const QUEUE = '/payments/review';

    private const REVIEWER = ['payments.view', 'payments.post'];

    private function member(Company $company, User $owner, array $permissions): User
    {
        $role = app(RoleManagementService::class)->save($company, $owner, [
            'name' => 'Synthetic payment role', 'slug' => 'payment_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true,
        ]);
        $actor = User::create(['name' => 'Synthetic payment user', 'username' => Str::random(12),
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

    private function cash(Company $company): int
    {
        return Account::where('company_id', $company->id)->where('code', '1000')->sole()->id;
    }

    private function document(Company $company, User $owner, string $type = 'invoice', string $currency = 'NGN', string $rate = '1', int $net = 10000): BusinessDocument
    {
        $service = app(DocumentService::class);

        return $service->post($service->create($company->id, [
            'type' => $type, 'issue_date' => $company->localNow()->toDateString(), 'currency' => $currency,
            'exchange_rate' => $rate, 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic payment account'],
            'lines' => [['description' => 'Synthetic subscription', 'quantity' => '1', 'unit_price_minor' => $net]],
        ], $owner->id), $owner->id);
    }

    private function approval(PaymentReview $review): array
    {
        return ['expected_revision' => $review->revision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function requestData(Company $company, array $overrides = []): array
    {
        return $overrides + ['direction' => 'receipt', 'payment_date' => $company->localNow()->toDateString(),
            'currency' => 'NGN', 'exchange_rate' => '1.00000000', 'amount' => '100.00',
            'cash_account_id' => (string) $this->cash($company), 'reference' => 'SYNTHETIC-REFERENCE'];
    }

    public function test_full_invoice_shortcut_requires_an_independent_reviewer_and_keeps_queue_access_scoped(): void
    {
        [$company, $owner] = $this->companyFixture();
        $maker = $this->member($company, $owner, ['documents.view', 'payments.prepare']);
        $reviewer = $this->member($company, $owner, self::REVIEWER);
        $manager = $this->member($company, $owner, ['settings.manage', 'accounting.manage']);
        $invoice = $this->document($company, $owner);
        $this->useAccount($company, $manager);
        $this->putJson(self::POLICY, ['enabled' => true, 'confirmed' => true])->assertForbidden();
        $this->useAccount($company, $owner);
        $this->policy(true);
        $this->assertDatabaseHas('audit_events', ['event' => 'payment.review_policy_changed', 'user_id' => $owner->id]);
        $this->post('/payments', $this->requestData($company))->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $ordinary = PaymentReview::sole();
        $this->postJson(self::QUEUE.'/'.$ordinary->id.'/approve', $this->approval($ordinary))->assertForbidden();

        $this->useAccount($company, $maker);
        $path = '/documents/view/'.$invoice->id;
        $this->get($path)->assertInertia(fn ($page) => $page->where('dailyOptions.paymentReviewRequired', true)
            ->where('dailyOptions.canRecordPayment', true)->has('dailyOptions.cashAccounts', 1));
        $data = ['mode' => 'full', 'expected_balance_minor' => 10000, 'confirmed' => true,
            'payment_date' => $company->localNow()->toDateString(), 'exchange_rate' => '1', 'cash_account_id' => $this->cash($company),
            'notes' => 'Synthetic invoice receipt evidence', 'idempotency_key' => (string) Str::uuid()];
        $this->post($path.'/record-payment', $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $this->post($path.'/record-payment', $data)->assertRedirect(self::QUEUE)->assertHeader('X-Idempotent-Replay', 'true');
        $review = PaymentReview::where('source_invoice_id', $invoice->id)->sole();
        $this->assertSame(10000, $invoice->fresh()->balance_minor);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_allocations', 0);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame(1, NumberSequence::where('company_id', $company->id)->where('key', 'payment:receipt')->sole()->next_number);
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->component('Payments/Review')->has('reviews.data', 1)
            ->where('reviews.data.0.id', $review->id)->where('reviews.data.0.can_approve', false)
            ->where('reviews.data.0.can_withdraw', true)->missing('reviews.data.0.snapshot.ledger'));
        $this->postJson('/payments', $this->requestData($company))->assertForbidden();
        $approval = $this->approval($review);
        $approvalPath = self::QUEUE.'/'.$review->id.'/approve';
        $this->postJson($approvalPath, $approval)->assertForbidden();

        [$other] = $this->companyFixture();
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->has('reviews.data', 0));
        $this->postJson($approvalPath, $approval)->assertNotFound();
        $this->assertNotSame($company->id, $other->id);
        $this->useAccount($company, $reviewer);
        $this->get(self::QUEUE)->assertInertia(fn ($page) => $page->has('reviews.data', 2)
            ->where('reviews.data.0.can_approve', true)->has('reviews.data.0.snapshot.ledger', 2));
        $this->postJson($approvalPath, array_replace($approval, ['confirmed' => false]))->assertUnprocessable();
        $this->postJson($approvalPath, array_replace($approval, ['expected_revision' => str_repeat('a', 64)]))->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $this->from(self::QUEUE)->post($approvalPath, $approval)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $this->post($approvalPath, $approval)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');

        $payment = Payment::sole();
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->balance_minor);
        $this->assertSame($maker->id, $payment->created_by);
        $this->assertSame($reviewer->id, $payment->posted_by);
        $this->assertSame($payment->id, $review->fresh()->payment_id);
        $this->assertSame('Synthetic invoice receipt evidence', $payment->notes);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseHas('audit_events', ['event' => 'document.payment_recorded', 'auditable_id' => $invoice->id, 'user_id' => $reviewer->id]);
        $this->assertDatabaseHas('audit_events', ['event' => 'payment.review_posted', 'auditable_id' => $review->id, 'user_id' => $reviewer->id]);
    }

    public function test_general_payment_keeps_cross_currency_and_advance_arithmetic_when_released(): void
    {
        [$company, $owner] = $this->companyFixture();
        $maker = $this->member($company, $owner, ['payments.view', 'payments.prepare']);
        $reviewer = $this->member($company, $owner, self::REVIEWER);
        $bill = $this->document($company, $owner, 'bill', 'USD', '1500', 1000);
        $this->policy(true);
        $data = $this->requestData($company, ['direction' => 'payment', 'amount' => '16200.00', 'allocations' => [
            ['document_id' => (string) $bill->id, 'document_amount' => '10.00', 'payment_amount' => '16000.00'],
        ]]);
        $this->useAccount($company, $maker);
        $this->post('/payments', $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $intent = PaymentReview::sole();
        $this->assertSame(1000, $bill->fresh()->balance_minor);
        $this->assertSame(1500000, $intent->snapshot['allocations'][0]['base_allocated_minor']);
        $this->assertSame(100000, $intent->snapshot['allocations'][0]['fx_gain_loss_minor']);
        $this->assertSame(20000, $intent->snapshot['base_unallocated_minor']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->useAccount($company, $reviewer);
        $this->postJson('/payments', $data)->assertForbidden();
        $this->post(self::QUEUE.'/'.$intent->id.'/approve', $this->approval($intent))->assertRedirect()->assertSessionHasNoErrors();
        $payment = Payment::sole();
        $allocation = $payment->allocations()->sole();
        $this->assertSame(20000, $payment->unallocated_minor);
        $this->assertSame(1500000, $allocation->base_allocated_minor);
        $this->assertSame(100000, $allocation->fx_gain_loss_minor);
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame(0, $bill->fresh()->metadata['base_balance_minor']);
        $entry = JournalEntry::where('source_type', 'payment')->sole();
        $this->assertSame(1620000, (int) $entry->lines()->sum('debit_minor'));
        $this->assertSame(1620000, (int) $entry->lines()->sum('credit_minor'));
        $this->assertSame($reviewer->id, $entry->posted_by);
    }

    public function test_second_equal_payment_becomes_stale_after_first_changes_the_balance(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, self::REVIEWER);
        $invoice = $this->document($company, $owner);
        $this->policy(true);
        $data = $this->requestData($company, ['amount' => '50.00', 'allocations' => [
            ['document_id' => $invoice->id, 'document_amount' => '50.00', 'payment_amount' => '50.00'],
        ]]);
        $this->post('/payments', $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $this->post('/payments', array_replace($data, ['reference' => 'ANOTHER-RECEIPT']))->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        [$first, $second] = PaymentReview::orderBy('id')->get()->all();
        $this->policy(false);
        $this->useAccount($company, $reviewer);
        $this->post(self::QUEUE.'/'.$first->id.'/approve', $this->approval($first))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(5000, $invoice->fresh()->balance_minor);
        $this->postJson(self::QUEUE.'/'.$second->id.'/approve', $this->approval($second))
            ->assertUnprocessable()->assertJsonPath('message', 'The reviewed balances or posting details changed. Decline this request and prepare a fresh one.');
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('pending', $second->fresh()->status);
        $this->post(self::QUEUE.'/'.$second->id.'/decline', ['expected_revision' => $second->revision(),
            'reason' => 'Invoice balance changed during an independent review'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('declined', $second->fresh()->status);
        $this->assertSame($reviewer->id, $second->fresh()->resolved_by);
        $this->assertSame(5000, $invoice->fresh()->balance_minor);
    }

    public function test_service_blocks_direct_posting_and_period_close_blocks_a_prepared_payment(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, self::REVIEWER);
        $this->policy(true);
        $data = $this->requestData($company);
        try {
            app(PaymentService::class)->post($company->id, $data + ['amount_minor' => 10000], $owner->id);
            $this->fail('The posting service accepted a payment without independent review.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('independent review', $error->getMessage());
        }
        $this->post('/payments', $data)->assertRedirect(self::QUEUE)->assertSessionHasNoErrors();
        $review = PaymentReview::sole();
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '<=', $data['payment_date'])
            ->whereDate('ends_on', '>=', $data['payment_date'])->sole();
        $close = app(CloseService::class);
        foreach (array_keys(CloseService::ITEMS) as $item) {
            $close->checklist($period, $item, true, $owner->id, 'Synthetic close review evidence');
        }
        $close->lock($period, $owner->id);
        $this->useAccount($company, $reviewer);
        $this->postJson(self::QUEUE.'/'.$review->id.'/approve', $this->approval($review))->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertSame(1, NumberSequence::where('company_id', $company->id)->where('key', 'payment:receipt')->sole()->next_number);
        $this->assertSame('pending', $review->fresh()->status);
        $this->assertFalse(AuditEvent::where('event', 'payment.review_posted')->exists());
    }
}

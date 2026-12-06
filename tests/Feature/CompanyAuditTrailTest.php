<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DocumentService;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class CompanyAuditTrailTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function member(Company $company, User $owner, array $permissions): User
    {
        $role = app(RoleManagementService::class)->save($company, $owner, [
            'name' => 'Synthetic company member', 'slug' => 'audit_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true,
        ]);
        $actor = User::create(['name' => 'Synthetic staff auditor', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        app(RoleManagementService::class)->assign($company, $owner, $actor, [$role->id]);

        return $actor;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    public function test_login_records_outcomes_without_credentials_and_keeps_platform_events_separate(): void
    {
        [$company, $owner] = $this->companyFixture();
        $owner->update(['password' => 'Synthetic-only-correct-sign-in']);
        Auth::logout();
        $this->flushSession();
        for ($attempt = 0; $attempt < 7; $attempt++) {
            $this->from('/login')->post('/login', ['login' => 'NOT-AN-ACCOUNT-PRIVATE-MARKER', 'password' => 'Synthetic-only-wrong-password'])
                ->assertRedirect('/login')->assertSessionHasErrors('login');
        }
        $attempts = AuditEvent::where('event', 'auth.login.failed')->orderBy('id')->get();
        $this->assertCount(6, $attempts);
        $this->assertSame('invalid_credentials', $attempts->first()->metadata['outcome']);
        $this->assertSame('rate_limited', $attempts->last()->metadata['outcome']);
        $this->assertNull($attempts->first()->user_id);
        $this->assertNull($attempts->first()->company_id);
        $this->assertStringNotContainsString('PRIVATE-MARKER', $attempts->toJson());
        $this->assertStringNotContainsString('wrong-password', $attempts->toJson());

        $this->post('/login', ['login' => $owner->username, 'password' => 'Synthetic-only-correct-sign-in'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($owner);
        $login = AuditEvent::where('event', 'auth.login.succeeded')->sole();
        $this->assertSame($company->id, $login->company_id);
        $this->assertSame($owner->id, $login->user_id);
        $this->get('/admin/audit?category=access')->assertInertia(fn ($page) => $page
            ->component('Admin/Audit')->has('events.data', 1)->where('events.data.0.event', 'auth.login.succeeded'));
        $this->get('/platform/audit')->assertForbidden();
        config(['services.platform.admin_ids' => [$owner->id]]);
        $this->get('/platform/audit')->assertInertia(fn ($page) => $page->where('platform', true)
            ->where('events.data.0.event', 'access.denied')->has('events.data', 7))
            ->assertDontSee('PRIVATE-MARKER');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertDatabaseHas('audit_events', ['event' => 'auth.logout', 'company_id' => $company->id, 'user_id' => $owner->id]);
    }

    public function test_permission_and_service_denials_are_logged_without_raw_paths_or_rolled_back_posting_receipts(): void
    {
        [$company, $owner] = $this->companyFixture();
        $staff = $this->member($company, $owner, ['dashboard.view']);
        $this->useAccount($company, $staff);
        $this->get('/reports/management.csv?note=PRIVATE-QUERY-MARKER')->assertForbidden();
        $record = AuditEvent::where('event', 'access.denied')->sole();
        $this->assertSame($staff->id, $record->user_id);
        $this->assertSame($company->id, $record->company_id);
        $this->assertSame('reports/management.csv', $record->metadata['route']);
        $this->assertSame('reports.export', $record->metadata['permission']);
        $this->assertStringNotContainsString('PRIVATE-QUERY-MARKER', $record->toJson());
        $this->assertDatabaseMissing('audit_events', ['event' => 'data.export_prepared']);

        $this->useAccount($company, $owner);
        $this->put('/admin/settings/finance/document-approval', ['enabled' => true, 'confirmed' => true])->assertSessionHasNoErrors();
        $invoice = app(DocumentService::class)->create($company->id, [
            'type' => 'invoice', 'issue_date' => $company->localNow()->toDateString(), 'currency' => 'NGN',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic company'],
            'lines' => [['description' => 'Synthetic approval control', 'quantity' => '1', 'unit_price_minor' => 10000]],
        ], $owner->id)->fresh();
        $key = (string) Str::uuid();
        $this->postJson('/documents/view/'.$invoice->id.'/approve', [
            'expected_revision' => $invoice->draftRevision(), 'confirmed' => true, 'idempotency_key' => $key,
        ])->assertForbidden();
        $denial = AuditEvent::where('event', 'access.denied')->where('user_id', $owner->id)->sole();
        $this->assertSame('documents/view/{document}/approve', $denial->metadata['route']);
        $this->assertSame('POST', $denial->metadata['method']);
        $this->assertDatabaseMissing('posting_request_receipts', ['request_key' => $key]);
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_auditor_can_filter_company_exports_and_master_changes_without_exposing_raw_payloads(): void
    {
        [$company, $owner] = $this->companyFixture();
        $auditor = $this->member($company, $owner, ['audit.view']);
        $this->post('/accounting/accounts', ['code' => '1007', 'name' => 'Synthetic separate bank ledger', 'type' => 'asset',
            'subtype' => 'bank', 'normal_balance' => 'debit'])->assertRedirect()->assertSessionHasNoErrors();
        $ledger = Account::where('company_id', $company->id)->where('code', '1007')->sole();
        $this->post('/banking/accounts', ['ledger_account_id' => $ledger->id, 'name' => 'Synthetic profile', 'currency' => 'NGN',
            'account_number' => '7777777777'])->assertRedirect()->assertSessionHasNoErrors();
        $this->put('/admin/settings', ['group' => 'mail', 'settings' => ['smtp_password' => 'SYNTHETIC-MAIL-PASSWORD']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_events', ['event' => 'account.created', 'company_id' => $company->id, 'auditable_id' => $ledger->id]);
        $bank = AuditEvent::where('event', 'company.bank.created')->sole();
        $this->assertSame($ledger->id, $bank->after['ledger_account_id']);
        $this->assertArrayNotHasKey('account_number', $bank->after);
        $saved = AuditEvent::where('event', 'company.settings.updated')->sole();
        $this->assertSame(['smtp_password'], $saved->metadata['fields']);
        $this->assertStringNotContainsString('SYNTHETIC-MAIL-PASSWORD', $saved->toJson());

        File::ensureDirectoryExists(storage_path('app/private'));
        $response = $this->get('/reports/management.csv')->assertOk();
        $this->assertStringContainsString('.csv', $response->headers->get('Content-Disposition'));
        File::delete($response->baseResponse->getFile()->getPathname());
        $this->get('/reports/management.csv?to=not-a-date')->assertRedirect();
        $export = AuditEvent::where('event', 'data.export_prepared')->sole();
        $this->assertSame('trial_balance.csv', $export->metadata['export']);
        $this->assertSame($owner->id, $export->user_id);
        app(AuditService::class)->record('contact.updated', after: ['notes' => 'RAW-AUDIT-NOTES-PRIVATE-MARKER'],
            companyId: $company->id, userId: $owner->id);
        [$other, $otherOwner] = $this->companyFixture();
        app(AuditService::class)->record('account.other_tenant_marker', companyId: $other->id, userId: $otherOwner->id);
        $this->useAccount($company, $auditor);
        $this->get('/admin/audit?category=master')->assertOk()->assertInertia(fn ($page) => $page
            ->has('events.data', 4)->where('events.data.0.event', 'contact.updated')->missing('events.data.0.after'))
            ->assertDontSee('RAW-AUDIT-NOTES-PRIVATE-MARKER')->assertDontSee('SYNTHETIC-MAIL-PASSWORD')->assertDontSee('other_tenant_marker');
        $this->get('/admin/audit?category=exports')->assertInertia(fn ($page) => $page
            ->has('events.data', 1)->where('events.data.0.details.export', 'trial_balance.csv'));
        $this->get('/reports/management.csv')->assertForbidden();
        $this->delete('/admin/audit/'.$export->id)->assertNotFound();
    }

    public function test_existing_audit_rows_cannot_be_edited_deleted_or_replaced(): void
    {
        [$company, $owner] = $this->companyFixture();
        $audit = app(AuditService::class);
        $event = $audit->record('synthetic.keep', after: ['status' => 'recorded'], companyId: $company->id, userId: $owner->id);
        foreach ([
            fn () => $event->update(['event' => 'synthetic.edited']),
            fn () => $event->delete(),
        ] as $change) {
            try {
                $change();
                $this->fail('The audit model permitted a change to a recorded event.');
            } catch (DomainException $error) {
                $this->assertStringContainsString('append-only', $error->getMessage());
            }
        }
        foreach ([
            fn () => DB::table('audit_events')->where('id', $event->id)->update(['event' => 'synthetic.edited']),
            fn () => DB::table('audit_events')->where('id', $event->id)->delete(),
            fn () => DB::statement('REPLACE INTO audit_events (id, event) VALUES (?, ?)', [$event->id, 'synthetic.replaced']),
        ] as $change) {
            try {
                $change();
                $this->fail('The database permitted an audit row to change.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('append-only', $error->getMessage());
            }
        }
        $this->assertSame('synthetic.keep', $event->fresh()->event);
        $this->assertSame(['status' => 'recorded'], $event->fresh()->after);
        $audit->record('synthetic.appended', companyId: $company->id, userId: $owner->id);
        $this->assertDatabaseCount('audit_events', 2);
    }

    public function test_network_audit_history_survives_explicitly_removing_an_unassociated_user(): void
    {
        $user = User::create(['name' => 'Synthetic disposable account', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $event = app(AuditService::class)->record('auth.login.failed', meta: ['outcome' => 'invalid_credentials'], userId: $user->id);
        $user->delete();
        $this->assertNull($event->fresh()->user_id);
        $this->assertSame(['outcome' => 'invalid_credentials'], $event->fresh()->metadata);
    }
}

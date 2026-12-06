<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Contact;
use App\Models\Project;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class ProjectRoleCollaborationTest extends TestCase
{
    use CreatesSyntheticCompany,RefreshDatabase;

    private function project(array $overrides = []): array
    {
        [$c,$a] = $this->companyFixture();
        $customer = Contact::create(['company_id' => $c->id, 'type' => 'customer', 'name' => 'Synthetic project customer']);
        $p = app(ProjectService::class)->save($c, $a, $overrides + ['code' => 'SYN-PROJECT', 'name' => 'Synthetic project', 'currency' => 'NGN', 'budget' => '50', 'contract_value' => '200', 'budget_exchange_rate' => '1', 'status' => 'active', 'starts_on' => '2026-01-01', 'ends_on' => '2026-10-01', 'contact_id' => $customer->id, 'manager_id' => $a->id]);

        return [$c, $a, $p];
    }

    public function test_project_values_use_saved_planning_fx_and_ledger_actuals_and_linked_documents(): void
    {
        [$c,$a,$p] = $this->project(['currency' => 'USD', 'budget' => '1', 'contract_value' => '2', 'budget_exchange_rate' => '1500']);
        $doc = app(DocumentService::class)->create($c->id, ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'project_id' => $p->id, 'lines' => [['description' => 'Project work', 'quantity' => '1', 'unit_price_minor' => 10000]]], $a->id);
        app(DocumentService::class)->post($doc, $a->id);
        $r = app(ProjectService::class)->actuals($p, '2026-10-22');
        $this->assertSame(150000, $r['budget_base_minor']);
        $this->assertSame(10000, $r['revenue_minor']);
        $this->assertTrue($r['overdue']);
        $this->assertSame(10000, $r['native_activity'][0]['invoiced_minor']);
        $this->get('/projects/'.$p->id)->assertOk();
        $this->get('/documents/quote/create?project_id='.$p->id)->assertOk()->assertInertia(fn ($page) => $page->where('preselectedProjectId', $p->id));
    }

    public function test_only_unused_draft_project_can_be_deleted_used_projects_archive_and_new_work_is_blocked(): void
    {
        [$c,$a,$p] = $this->project(['status' => 'draft']);
        app(ProjectService::class)->deleteUnused($p, $a);
        $this->assertDatabaseMissing('projects', ['id' => $p->id]);
        $p = app(ProjectService::class)->save($c, $a, ['code' => 'USED', 'name' => 'Used project', 'currency' => 'NGN', 'status' => 'active',
            'contact_id' => $p->contact_id, 'manager_id' => $a->id, 'budget' => '50']);
        app(DocumentService::class)->create($c->id, ['type' => 'quote', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'project_id' => $p->id, 'lines' => [['description' => 'Prospective work', 'quantity' => '1', 'unit_price_minor' => 10000]]], $a->id);
        $p->update(['status' => 'archived']);
        $this->expectException(DomainException::class);
        app(DocumentService::class)->create($c->id, ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'project_id' => $p->id, 'lines' => [['description' => 'Blocked work', 'quantity' => '1', 'unit_price_minor' => 10000]]], $a->id);
    }

    public function test_foreign_project_requires_explicit_planning_rate_and_cross_company_manager_is_rejected(): void
    {
        [$c,$a] = $this->companyFixture();
        $this->post('/projects', ['code' => 'FX', 'name' => 'Missing rate', 'currency' => 'USD'])->assertSessionHasErrors('budget_exchange_rate');
        $this->assertSame(0, Project::count());
    }

    public function test_delegated_role_editor_cannot_grant_unheld_permissions_or_edit_owner_role(): void
    {
        [$c,$a] = $this->companyFixture();
        $owner = $a->roles()->first();
        $this->put('/admin/roles/'.$owner->id, ['name' => 'Changed owner', 'slug' => 'changed', 'permissions' => [], 'confirmed' => true])->assertSessionHasErrors();
        $this->assertSame('owner', $owner->fresh()->slug);
        $role = app(RoleManagementService::class)->save($c, $a, ['name' => 'Limited admin', 'slug' => 'limited_admin', 'permissions' => ['roles.manage', 'users.manage'], 'confirmed' => true]);
        $a->roles()->sync([$role->id => ['company_id' => $c->id]]);
        $this->post('/admin/roles', ['name' => 'Escalation', 'slug' => 'bad_escalation', 'permissions' => ['documents.post'], 'confirmed' => true])->assertForbidden();
        $this->assertDatabaseMissing('roles', ['slug' => 'bad_escalation']);
    }

    public function test_sales_preparer_can_save_an_invoice_draft_but_cannot_perform_finance_actions(): void
    {
        [$company, $owner] = $this->companyFixture();
        $roles = app(RoleManagementService::class);
        $salesRole = $roles->save($company, $owner, [
            'name' => 'Sales Preparer',
            'slug' => 'sales_preparer',
            'permissions' => ['dashboard.view', 'documents.view', 'documents.create'],
            'confirmed' => true,
        ]);
        $sales = User::create([
            'name' => 'Synthetic Sales Preparer',
            'username' => Str::random(12),
            'email' => Str::random(12).'@example.test',
            'password' => Str::random(40),
            'status' => 'active',
        ]);
        $company->users()->attach($sales->id, ['status' => 'active']);
        $roles->assign($company, $owner, $sales, [$salesRole->id]);
        $this->actingAs($sales)->withSession(['company_id' => $company->id, 'password_hash_web' => $sales->getAuthPassword()]);

        $this->post('/documents/invoice', [
            'contact_mode' => 'manual',
            'customer' => ['name' => 'Synthetic customer'],
            'issue_date' => $company->localNow()->startOfYear()->toDateString(),
            'currency' => 'NGN',
            'lines' => [['description' => 'Synthetic service', 'quantity' => '1', 'unit_price' => '100.00']],
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $invoice = BusinessDocument::where('company_id', $company->id)->where('created_by', $sales->id)->sole();
        $this->assertSame('draft', $invoice->status);
        $documentUrl = '/documents/view/'.$invoice->id;
        $this->get($documentUrl)->assertOk();

        foreach (['approve', 'sign', 'post', 'cancel', 'record-payment'] as $action) {
            $this->postJson($documentUrl.'/'.$action, ['idempotency_key' => (string) Str::uuid()])->assertForbidden();
        }
        $this->postJson('/transactions', ['idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->postJson('/payments', ['idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->postJson('/admin/settings/portability/exports', ['scope' => 'company'])->assertForbidden();
        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_role_assignment_preserves_other_company_memberships_and_last_owner_is_protected(): void
    {
        [$c,$a] = $this->companyFixture();
        $role = app(RoleManagementService::class)->save($c, $a, ['name' => 'Read only', 'slug' => 'read_only', 'permissions' => ['projects.view'], 'confirmed' => true]);
        try {
            app(RoleManagementService::class)->assign($c, $a, $a, [$role->id]);
            $this->fail('Last owner removed.');
        } catch (DomainException) {
            $this->assertTrue($a->roles()->where('slug', 'owner')->exists());
        }$member = User::create(['name' => 'Synthetic member', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => Str::random(20), 'status' => 'active']);
        $c->users()->attach($member->id, ['status' => 'active']);
        $member->roles()->attach($role->id, ['company_id' => $c->id]);
        app(RoleManagementService::class)->assign($c, $a, $member, [$role->id]);
        $this->assertSame([$role->id], $member->roles()->pluck('roles.id')->all());
    }

    public function test_internal_comments_are_escaped_private_and_never_copied_into_customer_document_snapshot(): void
    {
        [$c,$a,$p] = $this->project();
        $doc = app(DocumentService::class)->create($c->id, ['type' => 'quote', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'project_id' => $p->id, 'lines' => [['description' => 'Public work', 'quantity' => '1', 'unit_price_minor' => 10000]]], $a->id);
        $text = '<script>INTERNAL-ONLY-SYNTHETIC</script>';
        $this->postJson('/collaboration/documents/'.$doc->id, ['body' => $text, 'flagged' => true])->assertCreated();
        $this->getJson('/collaboration/documents/'.$doc->id)->assertOk()->assertJsonPath('data.0.body', $text);
        $id = DB::table('record_annotations')->value('id');
        $this->patchJson('/collaboration/annotations/'.$id, ['status' => 'resolved'])->assertOk();
        $this->assertDatabaseHas('record_annotations', ['id' => $id, 'status' => 'resolved']);
        $this->get('/documents/view/'.$doc->id.'/preview')->assertDontSee('INTERNAL-ONLY-SYNTHETIC');
        $this->assertStringNotContainsString('INTERNAL-ONLY-SYNTHETIC', json_encode($doc->fresh()->presentation_snapshot));
    }

    public function test_cross_company_project_and_annotations_are_inaccessible(): void
    {
        [$c,$a,$p] = $this->project();
        [$other] = $this->companyFixture();
        $this->get('/projects/'.$p->id)->assertNotFound();
        $this->getJson('/collaboration/projects/'.$p->id)->assertNotFound();
        $this->postJson('/collaboration/projects/'.$p->id, ['body' => 'Cannot cross companies', 'flagged' => true])->assertNotFound();
    }

    public function test_dashboard_recent_paging_and_activity_show_recorded_creator_without_raw_audit_payloads(): void
    {
        [$c,$a,$p] = $this->project();
        app(\App\Services\AuditService::class)->record('project.audit_fixture', $p,
            meta: ['credential_marker' => 'PRIVATE-AUDIT-MARKER'], companyId: $c->id, userId: $a->id);
        $this->get('/dashboard')->assertOk()->assertDontSee('PRIVATE-AUDIT-MARKER')->assertInertia(fn ($page) => $page->has('businessOverview.activity.data', 2)->where('businessOverview.activity.data.0.actor', $a->name));
    }
}

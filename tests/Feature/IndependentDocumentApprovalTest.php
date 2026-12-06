<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\User;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentRevisionService;
use App\Services\DocumentService;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class IndependentDocumentApprovalTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const SETTINGS = '/admin/settings/finance/document-approval';

    private function member(Company $company, User $owner, array $permissions): User
    {
        $role = app(RoleManagementService::class)->save($company, $owner, [
            'name' => 'Review member', 'slug' => 'review_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true,
        ]);
        $member = User::create(['name' => 'Synthetic finance reviewer', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($member->id, ['status' => 'active']);
        app(RoleManagementService::class)->assign($company, $owner, $member, [$role->id]);

        return $member;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function data(Company $company, string $type = 'invoice'): array
    {
        return ['type' => $type, 'issue_date' => $company->localNow()->startOfYear()->toDateString(), 'currency' => 'NGN',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic customer'],
            'lines' => [['description' => 'Synthetic service', 'quantity' => '1', 'unit_price_minor' => 10000]]];
    }

    private function requestApproval(BusinessDocument $document)
    {
        return $this->postJson('/documents/view/'.$document->id.'/approve', [
            'expected_revision' => $document->fresh()->draftRevision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_only_a_company_owner_can_enable_the_audited_control(): void
    {
        [$company, $owner] = $this->companyFixture();
        $manager = $this->member($company, $owner, ['settings.manage', 'accounting.manage', 'accounting.view']);
        $this->useAccount($company, $manager);
        $this->get('/admin/settings/finance')->assertOk()->assertInertia(fn ($page) => $page
            ->where('documentApproval.enabled', false)->where('documentApproval.can_manage', false));
        $this->putJson(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertForbidden();

        $this->useAccount($company, $owner);
        $this->putJson(self::SETTINGS, ['enabled' => true, 'confirmed' => false])->assertUnprocessable();
        $this->put(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/admin/settings/finance')->assertOk()->assertInertia(fn ($page) => $page
            ->where('documentApproval.enabled', true)->where('documentApproval.can_manage', true));
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'document.approval_policy_changed', 'user_id' => $owner->id]);

        [$otherCompany] = $this->companyFixture();
        $this->get('/admin/settings/finance')->assertInertia(fn ($page) => $page->where('documentApproval.enabled', false));
        $this->assertDatabaseMissing('settings', ['company_id' => $otherCompany->id, 'key' => 'independent_document_approval']);
    }

    public function test_current_preparers_cannot_approve_or_post_and_independent_reviewer_can(): void
    {
        [$company, $owner] = $this->companyFixture();
        $permissions = ['documents.view', 'documents.create', 'documents.approve', 'documents.post'];
        $editor = $this->member($company, $owner, $permissions);
        $reviewer = $this->member($company, $owner, $permissions);
        $this->put(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertSessionHasNoErrors();
        $document = app(DocumentService::class)->create($company->id, $this->data($company), $owner->id);
        $path = '/documents/view/'.$document->id;

        $this->requestApproval($document)->assertForbidden();
        $this->postJson($path.'/post', ['expected_revision' => $document->draftRevision()])->assertUnprocessable();
        $this->useAccount($company, $editor);
        $this->put($path, [
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic customer'],
            'issue_date' => $document->issue_date->toDateString(), 'currency' => 'NGN',
            'notes' => 'Edited before review', 'lines' => [['description' => 'Updated service', 'quantity' => '1', 'unit_price' => '100.00']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->requestApproval($document)->assertForbidden();
        $this->get($path)->assertInertia(fn ($page) => $page->where('approvalAccess.needs_review', true)->where('approvalAccess.can_approve', false));
        $this->useAccount($company, $owner);
        $this->requestApproval($document)->assertForbidden();

        $this->useAccount($company, $reviewer);
        $this->get($path)->assertInertia(fn ($page) => $page->where('approvalAccess.can_approve', true));
        $this->requestApproval($document)->assertRedirect();
        $document->refresh();
        $this->assertSame('approved', $document->status);
        $this->assertSame($reviewer->id, $document->metadata['approval']['user_id']);
        $this->assertNull($document->signature_confirmation);
        $this->assertDatabaseCount('journal_entries', 0);

        $this->useAccount($company, $editor);
        $this->postJson($path.'/post', ['expected_revision' => $document->draftRevision()])->assertForbidden();
        $this->assertDatabaseCount('journal_entries', 0);
        $this->useAccount($company, $reviewer);
        $this->postJson($path.'/post', ['expected_revision' => str_repeat('a', 64)])->assertConflict();
        $this->post($path.'/post', ['expected_revision' => $document->draftRevision()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('journal_entries', ['source_type' => 'business_document', 'source_id' => $document->id, 'posted_by' => $reviewer->id]);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_existing_approved_quote_can_be_reviewed_and_the_legacy_post_route_cannot_approve_it(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, ['documents.view', 'documents.approve', 'documents.post']);
        $service = app(DocumentService::class);
        $quote = $service->create($company->id, $this->data($company, 'quote'), $owner->id)->fresh();
        $quote = app(DocumentLifecycleService::class)->approve($quote, $owner, $quote->draftRevision());
        $this->put(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertSessionHasNoErrors();
        $path = '/documents/view/'.$quote->id;
        $this->postJson($path.'/convert')->assertUnprocessable();
        $this->postJson($path.'/post')->assertUnprocessable();
        $this->requestApproval($quote)->assertForbidden();

        $this->useAccount($company, $reviewer);
        $this->requestApproval($quote)->assertRedirect();
        $this->useAccount($company, $owner);
        $this->post($path.'/convert')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('business_documents', ['converted_from_document_id' => $quote->id, 'status' => 'draft']);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_reopening_a_document_invalidates_review_and_attributes_the_new_revision(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, ['documents.view', 'documents.approve']);
        $this->put(self::SETTINGS, ['enabled' => true, 'confirmed' => true])->assertSessionHasNoErrors();
        $document = app(DocumentService::class)->create($company->id, $this->data($company), $owner->id)->fresh();
        $document = app(DocumentLifecycleService::class)->approve($document, $reviewer, $document->draftRevision());
        $reopened = app(DocumentRevisionService::class)->revise($document, $owner, $document->draftRevision(), 'Synthetic correction', (string) Str::uuid());
        $this->assertSame(2, $reopened->revision_number);
        $this->assertArrayNotHasKey('approval', $reopened->metadata);
        $this->requestApproval($reopened)->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->requestApproval($reopened)->assertRedirect();
        $this->assertSame(2, $reopened->fresh()->metadata['approval']['revision_number']);
        $this->assertDatabaseHas('document_revisions', ['business_document_id' => $document->id, 'revision_number' => 1]);
    }
}

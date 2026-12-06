<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\DocumentRevision;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Signatory;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentRevisionService;
use App\Services\DocumentService;
use App\Services\DocumentSigningService;
use App\Services\Portability\CompanyExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DocumentRevisionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $type = 'invoice'): array
    {
        $this->withoutVite();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 11, 3)->startOfDay());
        $actor = $this->user('Revision creator');
        $company = Company::create(['name' => 'Synthetic Revision Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        $this->actingAs($actor)->withSession(['password_hash_web' => $actor->password])->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->password]);
        $data = $this->payload() + ['type' => $type];
        $data['lines'][0]['unit_price_minor'] = 10000;
        unset($data['lines'][0]['unit_price']);
        $document = app(DocumentService::class)->create($company->id, $data, $actor->id)->fresh('lines');

        return [$actor, $company, $document];
    }

    private function user(string $name): User
    {
        return User::create(['name' => $name, 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
    }

    private function colleague(User $owner, Company $company): User
    {
        $user = $this->user('Another editor');
        $user->companies()->attach($company->id, ['status' => 'active']);
        foreach ($owner->roles()->wherePivot('company_id', $company->id)->get() as $role) {
            $user->roles()->attach($role->id, ['company_id' => $company->id]);
        }

        return $user;
    }

    private function payload(): array
    {
        return ['contact_mode' => 'manual', 'customer' => ['name' => 'Revision Buyer'], 'issue_date' => '2026-11-03',
            'currency' => 'NGN', 'exchange_rate' => '1', 'presentation' => ['title' => 'Original scope'],
            'lines' => [['description' => 'Original service', 'quantity' => '1', 'unit_price' => '100.00']]];
    }

    private function approve(BusinessDocument $document, User $actor): BusinessDocument
    {
        return app(DocumentLifecycleService::class)->approve($document, $actor, $document->draftRevision())->fresh('lines');
    }

    private function sign(BusinessDocument $document, User $actor, Company $company): array
    {
        $path = 'companies/'.$company->id.'/documents/signatures/'.Str::uuid().'.png';
        $image = UploadedFile::fake()->image('signature.png', 300, 100);
        Storage::disk('local')->put($path, file_get_contents($image->getRealPath()));
        $signatory = Signatory::create(['company_id' => $company->id, 'name' => 'Authorised Revision Signer', 'title' => 'Director', 'authorized_user_id' => $actor->id, 'signature_path' => $path, 'active' => true]);
        $service = app(DocumentSigningService::class);
        $review = $service->review($document, $actor, $signatory->id);

        return [$service->sign($document, $actor, $signatory->id, $review['hash']), $signatory];
    }

    private function request(BusinessDocument $document, array $extra = []): array
    {
        return $extra + ['expected_revision' => $document->draftRevision(), 'reason' => 'Customer requested a revised scope', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function revise(BusinessDocument $document): BusinessDocument
    {
        $this->post('/documents/view/'.$document->id.'/revise', $this->request($document))->assertRedirect('/documents/view/'.$document->id.'/edit')->assertSessionHasNoErrors();

        return $document->fresh('lines');
    }

    public static function types(): array
    {
        return [['quote'], ['proforma'], ['invoice'], ['bill']];
    }

    #[DataProvider('types')]
    public function test_creator_can_revise_and_archive_preserves_content_without_financial_side_effects(string $type): void
    {
        [$actor, , $document] = $this->fixture($type);
        $document = $this->approve($document, $actor);
        $originalHash = $document->draftRevision();
        $oldNumber = $document->number;
        $document = $this->revise($document);
        self::assertSame(2, $document->revision_number);
        self::assertSame($oldNumber, $document->number);
        self::assertSame($actor->id, $document->created_by);
        self::assertSame('draft', $document->status);
        self::assertNull($document->signature_confirmation);
        self::assertArrayNotHasKey('approval', $document->metadata);
        $archive = DocumentRevision::firstOrFail();
        self::assertSame($originalHash, $archive->content_sha256);
        self::assertSame('approved', $archive->snapshot['document']['status']);
        self::assertSame('Original service', $archive->snapshot['lines'][0]['description']);
        $pdf = $this->get('/documents/view/'.$document->id.'/revisions/1/pdf')->assertOk()->assertHeader('Cache-Control')->getContent();
        self::assertSame($archive->pdf_sha256, hash('sha256', $pdf));
        self::assertStringContainsString('Original scope', (new Parser)->parseContent($pdf)->getText());
        $this->put('/documents/view/'.$document->id, $this->payload() + ['expected_revision' => $document->draftRevision(), 'document_revision' => 2])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame($pdf, $this->get('/documents/view/'.$document->id.'/revisions/1/pdf')->getContent());
        self::assertSame(0, JournalEntry::count());
        self::assertSame(0, Payment::count());
        self::assertStringContainsString('Revision 2', app(DocumentPresentationService::class)->html($document->fresh()));
    }

    public function test_other_editor_cannot_revise_unsigned_approved_document_or_edit_reopened_revision(): void
    {
        [$actor, $company, $document] = $this->fixture();
        $other = $this->colleague($actor, $company);
        $document = $this->approve($document, $actor);
        $this->actingAs($other)->withSession(['password_hash_web' => $other->password])->postJson('/documents/view/'.$document->id.'/revise', $this->request($document))->assertForbidden();
        $this->actingAs($actor)->withSession(['password_hash_web' => $actor->password]);
        $document = $this->revise($document);
        $this->actingAs($other)->withSession(['password_hash_web' => $other->password])->get('/documents/view/'.$document->id.'/edit')->assertForbidden();
        $this->postJson('/documents/view/'.$document->id.'/preview', $this->payload() + ['expected_revision' => $document->draftRevision()])->assertForbidden();
        $this->postJson('/documents/view/'.$document->id.'/preview.pdf', $this->payload() + ['expected_revision' => $document->draftRevision()])->assertForbidden();
        $this->putJson('/documents/view/'.$document->id, $this->payload() + ['document_revision' => 2, 'expected_revision' => $document->draftRevision()])->assertForbidden();
    }

    public function test_signed_origin_remains_signer_restricted_after_reopening_and_revocation(): void
    {
        [$actor, $company, $document] = $this->fixture();
        $signer = $this->colleague($actor, $company);
        [$document, $delegation] = $this->sign($this->approve($document, $actor), $signer, $company);
        $oldConfirmation = $document->signature_confirmation;
        $this->postJson('/documents/view/'.$document->id.'/revise', $this->request($document))->assertForbidden();
        $this->actingAs($signer)->withSession(['password_hash_web' => $signer->password]);
        $document = $this->revise($document);
        self::assertTrue($document->revision_requires_signer);
        self::assertNull($document->signature_confirmation);
        $archive = DocumentRevision::firstOrFail();
        self::assertSame($oldConfirmation, json_decode($archive->snapshot['document']['signature_confirmation'], true));
        $text = (new Parser)->parseContent(base64_decode($archive->pdf_base64))->getText();
        self::assertStringContainsString('Authorised Revision Signer', $text);
        self::assertStringNotContainsString('Authorised Revision Signer', app(DocumentPresentationService::class)->html($document));
        $this->get('/documents/view/'.$document->id.'/edit')->assertOk();
        $uuid = (string) Str::uuid();
        $this->putJson('/document-drafts/'.$uuid, ['type' => 'invoice', 'document_id' => $document->id, 'document_revision' => 2, 'expected_revision' => 0, 'payload' => $this->payload()])->assertOk();
        $delegation->update(['active' => false]);
        $this->get('/documents/view/'.$document->id.'/edit')->assertForbidden();
        $this->getJson('/document-drafts/'.$uuid)->assertForbidden();
        $this->putJson('/document-drafts/'.$uuid, ['type' => 'invoice', 'document_id' => $document->id, 'document_revision' => 2, 'expected_revision' => 1, 'payload' => $this->payload()])->assertForbidden();
        $this->actingAs($actor)->withSession(['password_hash_web' => $actor->password])->get('/documents/view/'.$document->id.'/edit')->assertForbidden();
    }

    public function test_repeat_revision_is_idempotent_and_conflicting_reuse_is_rejected(): void
    {
        [$actor, , $document] = $this->fixture();
        $document = $this->approve($document, $actor);
        $request = $this->request($document);
        $url = '/documents/view/'.$document->id.'/revise';
        $this->post($url, $request)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $request)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1, DocumentRevision::count());
        self::assertSame(2, $document->fresh()->revision_number);
        $this->postJson($url, array_replace($request, ['reason' => 'A different request']))->assertConflict();
    }

    public function test_stale_save_post_approval_and_delayed_first_recovery_cannot_cross_revisions(): void
    {
        [$actor, , $document] = $this->fixture();
        $document = $this->approve($document, $actor);
        $old = $document->draftRevision();
        $document = $this->revise($document);
        $this->putJson('/documents/view/'.$document->id, $this->payload() + ['expected_revision' => $old, 'document_revision' => 2])->assertConflict();
        $this->putJson('/documents/view/'.$document->id, $this->payload() + ['document_revision' => 2])->assertConflict();
        $this->postJson('/documents/view/'.$document->id.'/post', ['expected_revision' => $old])->assertConflict();
        $this->postJson('/documents/view/'.$document->id.'/post', ['expected_revision' => $document->draftRevision()])->assertUnprocessable();
        $this->postJson('/documents/view/'.$document->id.'/approve', ['expected_revision' => $old, 'confirmed' => true])->assertUnprocessable();
        $uuid = (string) Str::uuid();
        $this->putJson('/document-drafts/'.$uuid, ['type' => 'invoice', 'document_id' => $document->id, 'document_revision' => 1, 'expected_revision' => 0, 'payload' => $this->payload()])->assertGone();
        self::assertFalse(DB::table('document_recovery_drafts')->where('id', $uuid)->exists());
        $document = $this->approve($document, $actor);
        $this->post('/documents/view/'.$document->id.'/post', ['expected_revision' => $document->draftRevision()])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('posted', $document->fresh()->status);
        self::assertSame(1, JournalEntry::count());
    }

    public function test_revised_quote_requires_explicit_approval_and_current_conversion_review(): void
    {
        [$actor, , $document] = $this->fixture('quote');
        // Preserve actual provenance from the compatible legacy route.
        app(DocumentService::class)->post($document, $actor->id);
        $document = $document->fresh();
        self::assertArrayNotHasKey('approval', $document->metadata);
        $document = $this->revise($document);
        $this->postJson('/documents/view/'.$document->id.'/post', ['expected_revision' => $document->draftRevision()])->assertUnprocessable();
        $document = $this->approve($document, $actor);
        $this->postJson('/documents/view/'.$document->id.'/convert', [])->assertConflict();
        $this->post('/documents/view/'.$document->id.'/convert', ['expected_revision' => $document->draftRevision()])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/documents/view/'.$document->id.'/revise', $this->request($document->fresh()))->assertUnprocessable();
        self::assertSame(0, JournalEntry::count());
    }

    public function test_pdf_failure_or_failed_commit_cannot_reopen_or_leave_partial_history(): void
    {
        [$actor, , $document] = $this->fixture();
        $document = $this->approve($document, $actor);
        $hash = $document->draftRevision();
        $failing = new class extends DocumentRevisionService
        {
            protected function renderArchive(BusinessDocument $document): string
            {
                throw new \RuntimeException('Synthetic PDF failure');
            }
        };
        try {
            $failing->revise($document, $actor, $hash, 'Synthetic failure test', (string) Str::uuid());
            self::fail('Expected render failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('Synthetic PDF failure', $e->getMessage());
        }
        self::assertSame($hash, $document->fresh()->draftRevision());
        self::assertSame(0, DocumentRevision::count());
        // An outer rollback models a commit failure after the archive has been inserted.
        DB::beginTransaction();
        app(DocumentRevisionService::class)->revise($document, $actor, $hash, 'Synthetic rollback test', (string) Str::uuid());
        DB::rollBack();
        self::assertSame($hash, $document->fresh()->draftRevision());
        self::assertSame(0, DocumentRevision::count());
    }

    public function test_posted_documents_and_cross_tenant_history_are_protected(): void
    {
        [$actor, $company, $document] = $this->fixture();
        $document = $this->revise($this->approve($document, $actor));
        $document = $this->approve($document, $actor);
        app(DocumentService::class)->post($document, $actor->id, $document->draftRevision());
        $this->postJson('/documents/view/'.$document->id.'/revise', $this->request($document->fresh()))->assertUnprocessable();
        [$other, $otherCompany] = $this->fixture();
        $this->get('/documents/view/'.$document->id.'/revisions/1/pdf')->assertNotFound();
        $this->postJson('/documents/view/'.$document->id.'/revise', $this->request($document->fresh()))->assertNotFound();
    }

    public function test_portable_export_fails_clearly_instead_of_omitting_revision_history(): void
    {
        [$actor, $company, $document] = $this->fixture();
        $document = $this->revise($this->approve($document, $actor));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('revision history');
        app(CompanyExport::class)->create($company, $actor, 'company');
    }

    public function test_legacy_missing_snapshot_reopens_safely_and_preview_retains_revision_identity(): void
    {
        [$actor, , $document] = $this->fixture();
        $document = $this->approve($document, $actor);
        $document->update(['presentation_snapshot' => null]);
        $document = $this->revise($document);
        self::assertNull($document->presentation_snapshot);
        $this->get('/documents/view/'.$document->id)->assertOk();
        $preview = $this->postJson('/documents/view/'.$document->id.'/preview', $this->payload() + ['expected_revision' => $document->draftRevision(), 'document_revision' => 2])->assertOk()->json('html');
        self::assertStringContainsString('Revision 2', $preview);
        self::assertStringContainsString('Acceptance &amp; authorised signature', $preview);
    }

    public function test_authority_or_content_change_during_render_prevents_archive_commit(): void
    {
        [$actor, , $document] = $this->fixture();
        $document = $this->approve($document, $actor);
        $hash = $document->draftRevision();
        $failing = new class extends DocumentRevisionService
        {
            public int $actorId;

            protected function renderArchive(BusinessDocument $document): string
            {
                User::whereKey($this->actorId)->update(['status' => 'suspended']);

                return '%PDF-synthetic-only';
            }
        };
        $failing->actorId = $actor->id;
        try {
            $failing->revise($document, $actor, $hash, 'Revocation during render', (string) Str::uuid());
            self::fail('Suspended actor was allowed to commit.');
        } catch (HttpException $failure) {
            self::assertSame(403, $failure->getStatusCode());
        }
        self::assertSame($hash, $document->fresh()->draftRevision());
        self::assertSame(0, DocumentRevision::count());
    }

    public function test_archived_pdf_tampering_is_detected_and_model_changes_are_rejected(): void
    {
        [$actor, , $document] = $this->fixture();
        $document = $this->revise($this->approve($document, $actor));
        DB::table('document_revisions')->update(['pdf_base64' => base64_encode('tampered')]);
        $this->get('/documents/view/'.$document->id.'/revisions/1/pdf')->assertConflict();
        $this->expectException(\DomainException::class);
        DocumentRevision::firstOrFail()->update(['reason' => 'Not permitted']);
    }
}

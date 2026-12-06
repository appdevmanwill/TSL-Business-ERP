<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\DocumentRecoveryDraft;
use App\Models\DocumentRevision;
use App\Models\JournalEntry;
use App\Models\Signatory;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Controlled edits retain the outgoing content, signature and PDF in one atomic archive. */
class DocumentRevisionService
{
    public function assertEditor(BusinessDocument $document, User $actor, bool $lock = false): void
    {
        abort_unless($actor->hasPermission($document->company_id, 'documents.view')
            && $actor->hasPermission($document->company_id, 'documents.create'), 403);
        if ($document->signature_confirmation || $document->revision_requires_signer) {
            abort_unless($actor->hasPermission($document->company_id, 'documents.sign'), 403);
            $query = Signatory::where('company_id', $document->company_id)->where('active', true)
                ->where('authorized_user_id', $actor->id)->orderBy('id');
            if ($lock) {
                $query->lockForUpdate();
            }
            abort_unless($query->first(), 403, 'A current signing delegation is required to revise this document.');
        } elseif ($document->status === 'approved' || (int) $document->revision_number > 1) {
            abort_unless((int) $document->created_by === (int) $actor->id, 403, 'Only the creator may edit this unsigned approved document.');
        }
    }

    public function assertEditable(BusinessDocument $document, User $actor, bool $lock = false): void
    {
        $this->assertEditor($document, $actor, $lock);
        abort_unless($document->status === 'draft' && ! $document->signature_confirmation, 422, 'Use Revise to edit an approved or signed document.');
    }

    public function assertToken(BusinessDocument $document, ?string $expected): void
    {
        abort_unless(is_string($expected) && hash_equals($document->draftRevision(), $expected), 409,
            'This document changed. Reload and review the current revision before continuing.');
    }

    public function assertGeneration(BusinessDocument $document, ?int $generation): void
    {
        abort_unless((int) ($document->revision_number ?? 1) === (int) ($generation ?? 1), 410,
            'This form belongs to an earlier document revision. Open the current revision.');
    }

    public function assertCanRevise(BusinessDocument $document, User $actor, bool $lock = false): void
    {
        $this->assertEditor($document, $actor, $lock);
        if (! in_array($document->type, ['quote', 'proforma', 'invoice', 'bill'], true)
            || ! ($document->status === 'approved' || ($document->status === 'draft' && $document->signature_confirmation))) {
            throw new DomainException('Only approved documents or signed drafts can be revised. Posted or paid records use financial corrections.');
        }
        if ($document->allocations()->exists()
            || JournalEntry::where('company_id', $document->company_id)->where('source_type', 'business_document')->where('source_id', $document->id)->exists()
            || BusinessDocument::where('company_id', $document->company_id)->where(fn ($q) => $q->where('source_document_id', $document->id)->orWhere('converted_from_document_id', $document->id))->exists()) {
            throw new DomainException('Resolve dependent financial or converted documents before revising this document.');
        }
    }

    public function capabilities(BusinessDocument $document, User $actor): array
    {
        $result = ['can_edit' => false, 'can_revise' => false, 'reason' => null];
        try {
            $this->assertEditable($document, $actor);
            $result['can_edit'] = true;
        } catch (HttpException $e) {
            // Separate eligibility for the Revise action below.
        }
        try {
            $this->assertCanRevise($document, $actor);
            $result['can_revise'] = true;
        } catch (DomainException|HttpException $e) {
            $result['reason'] = $e->getMessage();
        }

        return $result;
    }

    /** Render without locks. Commit rechecks the exact detached content and current authority. */
    public function revise(BusinessDocument $document, User $actor, string $expected, string $reason, string $key): BusinessDocument
    {
        Validator::make(compact('expected', 'reason', 'key'), [
            'expected' => 'required|string|size:64', 'reason' => 'required|string|min:5|max:1000', 'key' => 'required|uuid',
        ])->validate();
        $key = strtolower($key);
        $requestHash = hash('sha256', json_encode([$document->id, $actor->id, $expected, $reason], JSON_THROW_ON_ERROR));
        $prepared = DB::transaction(function () use ($document, $actor, $expected, $key, $requestHash) {
            $locked = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEditor($locked, $actor, true);
            if ($this->replayed($locked, $actor, $key, $requestHash)) {
                return null;
            }
            $this->assertCanRevise($locked, $actor, true);
            $this->assertToken($locked, $expected);
            $locked->load('lines');

            return $locked;
        });
        if ($prepared === null) {
            return $document->fresh('lines');
        }
        $snapshot = ['schema_version' => 1, 'provenance' => 'reconstructed_at_revision',
            'document' => $prepared->getAttributes(), 'lines' => $prepared->lines->map(fn ($line) => $line->getAttributes())->all()];
        if (strlen(json_encode($snapshot, JSON_THROW_ON_ERROR)) > 8 * 1024 * 1024) {
            throw new DomainException('This document is too large for a safe revision archive. Contact your administrator.');
        }
        $pdf = $this->renderArchive($prepared);
        if (! str_starts_with($pdf, '%PDF-') || strlen($pdf) > 4 * 1024 * 1024) {
            throw new DomainException('The revision PDF could not be archived within the supported size. The document is unchanged.');
        }

        try {
            return DB::transaction(function () use ($document, $actor, $expected, $reason, $key, $requestHash, $snapshot, $pdf) {
                $locked = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
                $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertEditor($locked, $actor, true);
                if ($this->replayed($locked, $actor, $key, $requestHash)) {
                    return $locked->load('lines');
                }
                $this->assertCanRevise($locked, $actor, true);
                $this->assertToken($locked, $expected);
                $number = (int) ($locked->revision_number ?? 1);
                DocumentRevision::create(['company_id' => $locked->company_id, 'business_document_id' => $locked->id,
                    'revision_number' => $number, 'prior_status' => $locked->status, 'reason' => $reason,
                    'actor_id' => $actor->id, 'actor_name' => $actor->name, 'request_key' => $key, 'request_sha256' => $requestHash,
                    'content_sha256' => $expected, 'snapshot' => $snapshot, 'pdf_base64' => base64_encode($pdf),
                    'pdf_sha256' => hash('sha256', $pdf), 'created_at' => now()]);
                $metadata = $locked->metadata ?? [];
                unset($metadata['approval']);
                $presentation = $locked->presentation ?? [];
                $presentation['signatory_ids'] = [];
                $currentSnapshot = $locked->presentation_snapshot;
                if ($currentSnapshot) {
                    $currentSnapshot['signatories'] = [];
                }
                $locked->update(['revision_number' => $number + 1,
                    'revision_requires_signer' => (bool) ($locked->revision_requires_signer || $locked->signature_confirmation),
                    'status' => 'draft', 'signature_confirmation' => null, 'posted_by' => null, 'posted_at' => null,
                    'metadata' => $metadata, 'presentation' => $presentation, 'presentation_snapshot' => $currentSnapshot]);
                DocumentRecoveryDraft::where('company_id', $locked->company_id)->where('document_id', $locked->id)
                    ->whereNull('consumed_at')->update(['consumed_at' => now(), 'payload' => '[]']);
                app(AuditService::class)->record('document.revised', $locked, ['revision_number' => $number],
                    ['revision_number' => $number + 1, 'reason' => $reason, 'archived_content_sha256' => $expected], [], $locked->company_id, $actor->id);

                return $locked->fresh('lines');
            });
        } catch (UniqueConstraintViolationException $failure) {
            abort(409, 'A revision request was already committed. Reload the current document before retrying.');
        }
    }

    protected function renderArchive(BusinessDocument $document): string
    {
        return Pdf::loadHTML(app(DocumentPresentationService::class)->html($document, true))->setPaper('a4')->setOptions([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultMediaType' => 'print',
        ])->output();
    }

    private function replayed(BusinessDocument $document, User $actor, string $key, string $hash): bool
    {
        $record = DocumentRevision::where('company_id', $document->company_id)->where('request_key', $key)
            ->first(['business_document_id', 'actor_id', 'request_sha256']);
        if (! $record) {
            return false;
        }
        abort_unless((int) $record->business_document_id === (int) $document->id && (int) $record->actor_id === (int) $actor->id
            && hash_equals($record->request_sha256, $hash), 409, 'This revision request key was already used for different content.');

        return true;
    }
}

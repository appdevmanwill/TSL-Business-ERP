<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\JournalEntry;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Orchestrates existing posting/allocation services; never creates an alternate ledger. */
final class DocumentLifecycleService
{
    public function __construct(private readonly DocumentApprovalPolicy $approvalPolicy) {}

    /** Approval is a review decision. It never records a receipt, signature or journal. */
    public function approve(BusinessDocument $document, User $actor, string $expectedRevision): BusinessDocument
    {
        abort_unless($actor->hasPermission($document->company_id, 'documents.approve')
            && $actor->hasPermission($document->company_id, 'documents.view'), 403);

        return DB::transaction(function () use ($document, $actor, $expectedRevision) {
            $locked = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            $independent = $this->approvalPolicy->requiredFor($locked, lock: true);
            $needsFreshReview = $independent && $locked->status === 'approved' && ! $this->approvalPolicy->hasIndependentApproval($locked);
            if ($locked->status !== 'draft' && ! $needsFreshReview) {
                throw new DomainException('Only a draft document can be approved.');
            }
            if (! hash_equals($locked->draftRevision(), $expectedRevision)) {
                throw new DomainException('The document changed since review. Reload before approving.');
            }
            $approval = ['user_id' => $actor->id, 'at' => now()->toIso8601String(), 'review_sha256' => $expectedRevision, 'revision_number' => (int) ($locked->revision_number ?? 1)];
            if ($independent) {
                $preparers = $this->approvalPolicy->preparers($locked, lock: true);
                if (! $preparers) {
                    throw new DomainException('This document has no recorded preparer. Return it for preparation before approval.');
                }
                abort_if(in_array($actor->id, $preparers, true), 403, 'Ask a colleague who did not prepare this revision to approve it.');
                $approval += ['independent_review' => true, 'preparer_ids' => $preparers];
            }
            $previousStatus = $locked->status;
            app(DocumentPresentationService::class)->freeze($locked);
            $locked->update(['status' => 'approved', 'metadata' => array_merge($locked->metadata ?? [], [
                'approval' => $approval,
            ])]);
            app(AuditService::class)->record('document.approved', $locked, ['status' => $previousStatus],
                ['status' => 'approved'] + $approval, [], $locked->company_id, $actor->id);

            return $locked->fresh();
        });
    }

    /** Cancellation retains the number, lines, files and original source audit rather than erasing evidence. */
    public function cancelUnposted(BusinessDocument $document, User $actor, string $reason): void
    {
        abort_unless($actor->hasPermission($document->company_id, 'documents.cancel'), 403);
        DB::transaction(function () use ($document, $actor, $reason) {
            $document = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            if (! in_array($document->status, ['draft', 'approved'], true)) {
                throw new DomainException('Posted financial documents cannot be deleted. Use a source-linked credit or controlled reversal.');
            }
            if ($document->allocations()->exists()
                || JournalEntry::where('company_id', $document->company_id)->where('source_type', 'business_document')->where('source_id', $document->id)->exists()
                || BusinessDocument::where('company_id', $document->company_id)->where(fn ($q) => $q->where('source_document_id', $document->id)->orWhere('converted_from_document_id', $document->id))->exists()) {
                throw new DomainException('This document has dependent financial or converted records. Resolve those records before cancelling it.');
            }
            $source = $document->converted_from_document_id;
            if ($source) {
                BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($source);
            }
            $before = $document->only(['status', 'converted_from_document_id']);
            $document->update(['status' => 'cancelled', 'converted_from_document_id' => null,
                'metadata' => array_merge($document->metadata ?? [], ['cancellation' => ['reason' => $reason, 'user_id' => $actor->id,
                    'at' => now()->toIso8601String(), 'conversion_source_id' => $source]])]);
            if ($document->type === 'bill') {
                app(ProcurementBillMatcher::class)->release($document);
            }
            app(AuditService::class)->record('document.cancelled', $document, $before, ['status' => 'cancelled', 'reason' => $reason,
                'conversion_source_id' => $source], [], $document->company_id, $actor->id);
        });
    }
}

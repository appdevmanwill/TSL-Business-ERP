<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\BusinessDocument;
use App\Models\InventoryOperation;
use App\Models\User;
use DomainException;

final class DocumentApprovalPolicy
{
    public function __construct(private readonly FinanceReviewSettings $settings) {}

    public function enabled(int $companyId, bool $lock = false): bool
    {
        return $this->settings->enabled($companyId, FinanceReviewSettings::DOCUMENTS, $lock);
    }

    /** The audit events are written in the same transactions as draft creation, edit and revision. */
    public function preparers(BusinessDocument $document, bool $lock = false): array
    {
        $events = AuditEvent::where('company_id', $document->company_id)
            ->where('auditable_type', BusinessDocument::class)->where('auditable_id', $document->id);
        $revision = (clone $events)->where('event', 'document.revised')->latest('id');
        $reopened = ($lock ? $revision->sharedLock() : $revision)->first(['id', 'user_id']);
        $edits = $events->where('event', 'document.updated')->where('id', '>', $reopened?->id ?? 0);
        $ids = ($lock ? $edits->sharedLock() : $edits)->pluck('user_id')->all();
        $ids[] = $document->created_by;
        if ($reopened) {
            $ids[] = $reopened->user_id;
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    public function hasIndependentApproval(BusinessDocument $document): bool
    {
        $approval = $document->metadata['approval'] ?? [];

        return $document->status === 'approved'
            && ($approval['independent_review'] ?? false) === true
            && (int) ($approval['revision_number'] ?? 0) === $document->revision_number;
    }

    public function assertReviewed(BusinessDocument $document): void
    {
        if (! $this->hasIndependentApproval($document)) {
            throw new DomainException('The current document requires independent approval before posting or conversion.');
        }
    }

    public function canPost(BusinessDocument $document, int $actorId): bool
    {
        return $this->hasIndependentApproval($document)
            && ! in_array($actorId, $document->metadata['approval']['preparer_ids'] ?? [], true);
    }

    public function actions(BusinessDocument $document, User $actor): array
    {
        $awaitingApproval = in_array($document->status, ['draft', 'approved'], true);
        $required = $awaitingApproval && $this->requiredFor($document);
        $needsReview = $required && ! $this->hasIndependentApproval($document);
        $preparers = $needsReview ? $this->preparers($document) : [];
        $stockPosting = ! $document->inventory_supplier_return_id || ($actor->hasPermission($document->company_id, 'journals.post')
            && ! InventoryOperation::where('company_id', $document->company_id)->whereKey($document->inventory_supplier_return_id)
                ->where('prepared_by', $actor->id)->exists());

        return [
            'needs_review' => $needsReview,
            'needs_preparer' => $needsReview && ! $preparers,
            'can_approve' => ($required ? $needsReview && $preparers && ! in_array($actor->id, $preparers, true) : $document->status === 'draft')
                && $actor->hasPermission($document->company_id, 'documents.approve'),
            'can_post' => (! $required || $this->canPost($document, $actor->id))
                && $actor->hasPermission($document->company_id, 'documents.post')
                && $stockPosting,
        ];
    }

    public function requiredFor(BusinessDocument $document, bool $lock = false): bool
    {
        return $document->inventory_supplier_return_id || ($document->metadata['recurring_invoice'] ?? false) === true
            || $this->enabled($document->company_id, lock: $lock);
    }
}

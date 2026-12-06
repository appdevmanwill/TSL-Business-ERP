<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\Signatory;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** A separately authorised signing record with an immutable image/name snapshot. */
class DocumentSigningService
{
    public function review(BusinessDocument $document, User $actor, int $signatoryId): array
    {
        abort_unless($actor->hasPermission($document->company_id, 'documents.sign') && $actor->hasPermission($document->company_id, 'documents.view'), 403);
        if (! in_array($document->status, ['draft', 'approved', 'posted', 'paid'], true) || $document->signature_confirmation) {
            throw new DomainException('Only an unsigned active document can be signed. A recorded signature cannot be replaced.');
        }
        $signatory = Signatory::where('company_id', $document->company_id)->where('active', true)->findOrFail($signatoryId);
        abort_unless((int) $signatory->authorized_user_id === (int) $actor->id && $actor->isCompanyMember($document->company_id), 403, 'You are not authorised to apply this signature.');
        $presentation = app(DocumentPresentationService::class);
        $signatureData = $presentation->imageData($document->company_id, $signatory->signature_path, 'signature');
        if (! $signatureData) {
            throw new DomainException('Upload a signature image to your authorised signatory profile before signing.');
        }
        $document->load('lines');
        $proposal = clone $document;
        $snapshot = $document->presentation_snapshot ?: $presentation->prepare($document->company_id, ['type' => $document->type, 'contact_id' => $document->contact_id, 'signatory_ids' => [$signatoryId], 'presentation' => $document->presentation['layout'] ?? []], $document)['presentation_snapshot'];
        $snapshot['signatories'] = [$signatory->only(['id', 'name', 'title']) + ['signature_data' => $signatureData]];
        $proposal->presentation_snapshot = $snapshot;
        $proposal->signature_confirmation = ['kind' => 'signature_review', 'user_id' => $actor->id,
            'confirmed_at' => now()->toIso8601String(), 'signed_at' => now()->toIso8601String()];
        $config = $document->presentation ?? ['layout' => $presentation->defaults($document->type)];
        $config['signatory_ids'] = [$signatory->id];
        $config['layout']['blocks'] = array_map(fn ($block) => $block['key'] === 'signatories' ? array_replace($block, ['visible' => true]) : $block, $config['layout']['blocks'] ?? $presentation->defaults()['blocks']);
        $proposal->presentation = $config;
        $hashSnapshot = $snapshot;
        unset($hashSnapshot['captured_at']);
        $hash = hash('sha256', json_encode([$document->draftRevision(), $proposal->presentation, $hashSnapshot, $actor->id], JSON_THROW_ON_ERROR));

        return ['document' => $proposal, 'hash' => $hash, 'signatory' => $signatory->only(['id', 'name', 'title'])];
    }

    public function sign(BusinessDocument $document, User $actor, int $signatoryId, string $expectedHash): BusinessDocument
    {
        return DB::transaction(function () use ($document, $actor, $signatoryId, $expectedHash) {
            $locked = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            // Also lock the delegation so revocation and signing serialize.
            Signatory::where('company_id', $locked->company_id)->lockForUpdate()->findOrFail($signatoryId);
            $review = $this->review($locked, $actor, $signatoryId);
            if (! hash_equals($review['hash'], $expectedHash)) {
                throw new DomainException('The document or signing authority changed. Review the signature preview again.');
            }
            $locked->presentation = $review['document']->presentation;
            $locked->presentation_snapshot = $review['document']->presentation_snapshot;
            $locked->signature_confirmation = ['version' => 2, 'kind' => 'authorized_signature', 'user_id' => $actor->id,
                'actor_name' => $actor->name, 'signatory' => $review['signatory'], 'confirmed_at' => now()->toIso8601String(),
                'signed_at' => now()->toIso8601String(), 'review_sha256' => $review['hash']];
            $locked->save();
            app(AuditService::class)->record('document.signature_confirmed', $locked, [], $locked->signature_confirmation, [], $locked->company_id, $actor->id);

            return $locked->fresh('lines');
        });
    }
}

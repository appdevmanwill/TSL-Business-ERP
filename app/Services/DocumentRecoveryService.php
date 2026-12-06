<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\DocumentRecoveryDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Private, optimistic-concurrency recovery; incomplete forms never create financial records. */
class DocumentRecoveryService
{
    public function owned(int $companyId, int $userId): Builder
    {
        return DocumentRecoveryDraft::where('company_id', $companyId)->where('user_id', $userId);
    }

    public function serialize(DocumentRecoveryDraft $draft): array
    {
        return ['uuid' => $draft->id, 'revision' => $draft->revision, 'payload' => $draft->payload,
            'updated_at' => $draft->updated_at?->toIso8601String(), 'type' => $draft->type, 'document_id' => $draft->document_id, 'document_revision' => $draft->document_revision];
    }

    public function options(int $companyId, int $userId, string $type, ?int $documentId, ?string $selected = null, bool $new = false): array
    {
        $generation = 1;
        if ($documentId) {
            $document = BusinessDocument::where('company_id', $companyId)->findOrFail($documentId);
            app(DocumentRevisionService::class)->assertEditable($document, User::findOrFail($userId));
            $generation = (int) $document->revision_number;
        }
        $query = $this->owned($companyId, $userId)->where('document_revision', $generation)->where('type', $type)->where('document_id', $documentId)->whereNull('consumed_at')->latest('updated_at');
        $draft = $new ? null : ($selected ? (clone $query)->whereKey($selected)->firstOrFail() : (clone $query)->first());

        return ['draft' => $draft ? $this->serialize($draft) : ['uuid' => (string) Str::uuid(), 'revision' => 0, 'payload' => null, 'updated_at' => null, 'document_revision' => $generation],
            'drafts' => $query->limit(30)->get()->map(fn ($item) => collect($this->serialize($item))->except('payload')->all())->all()];
    }

    /** Must run in the same transaction as final document creation/update. */
    public function consume(?string $id, int $companyId, int $userId, string $type, ?int $documentId, callable $save, ?int $generation = null): BusinessDocument
    {
        if ($documentId) {
            $document = BusinessDocument::where('company_id', $companyId)->lockForUpdate()->findOrFail($documentId);
            app(DocumentRevisionService::class)->assertEditable($document, User::findOrFail($userId), true);
            app(DocumentRevisionService::class)->assertGeneration($document, $generation);
        }
        $draft = null;
        if ($id) {
            // Reserve with an exclusive duplicate-key lock, avoiding shared-lock upgrades
            // when autosave and final creation arrive together.
            DB::table('document_recovery_drafts')->upsert([['id' => $id, 'company_id' => $companyId, 'user_id' => $userId,
                'document_id' => $documentId, 'document_revision' => $generation ?? 1, 'type' => $type, 'payload' => '[]', 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]], ['id'], ['id']);
            $draft = $this->owned($companyId, $userId)->whereKey($id)->lockForUpdate()->firstOrFail();
        }
        if ($draft) {
            abort_unless($draft->type === $type && $draft->document_id === $documentId, 404);
            abort_unless((int) $draft->document_revision === (int) ($generation ?? 1), 410, 'This form belongs to an earlier document revision.');
            abort_if($draft->consumed_at !== null, 410, 'This draft has already been completed. Open the saved document.');
        }
        $document = $save();
        if ($draft) {
            $draft->update(['consumed_at' => now(), 'revision' => $draft->revision + 1, 'payload' => []]);
        }

        return $document;
    }
}

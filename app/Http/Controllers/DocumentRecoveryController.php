<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\DocumentRecoveryDraft;
use App\Services\CompanyContext;
use App\Services\DocumentPresentationService;
use App\Services\DocumentRecoveryService;
use App\Services\DocumentRevisionService;
use App\Services\FinancialDimensions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DocumentRecoveryController extends Controller
{
    public function show(Request $request, CompanyContext $context, DocumentRecoveryService $service, string $uuid)
    {
        $company = $context->current($request);
        $draft = $service->owned($company->id, $request->user()->id)->findOrFail($uuid);
        abort_if($draft->consumed_at !== null, 410, 'This form has already been completed.');
        if ($draft->document_id) {
            $document = BusinessDocument::where('company_id', $company->id)->findOrFail($draft->document_id);
            app(DocumentRevisionService::class)->assertEditable($document, $request->user());
            app(DocumentRevisionService::class)->assertGeneration($document, $draft->document_revision);
        }

        return response()->json($service->serialize($draft));
    }

    public function update(Request $request, CompanyContext $context, DocumentRecoveryService $service, string $uuid)
    {
        abort_unless(Str::isUuid($uuid), 404);
        $company = $context->current($request);
        $data = $request->validate(['type' => 'required|in:'.implode(',', array_keys(DocumentPresentationService::TITLES)),
            'document_id' => 'nullable|integer', 'document_revision' => 'nullable|integer|min:1', 'expected_revision' => 'required|integer|min:0|max:2147483646',
            'payload' => 'required|array:contact_mode,contact_id,customer,save_customer,source_document_id,project_id,service_contract_id,issue_date,due_date,currency,exchange_rate,reference,notes,terms,template_id,bank_account_ids,signatory_ids,payment_terms,presentation,lines,accounting,idempotency_key,expected_revision,expected_calculation_hash,expected_presentation_hash,draft_id,document_revision,'.implode(',', FinancialDimensions::FIELDS),
            'payload.lines' => 'sometimes|array|max:500',
        ] + array_fill_keys(array_map(fn (string $field) => 'payload.'.$field, FinancialDimensions::FIELDS), 'nullable|integer|min:1'));
        abort_if(strlen(json_encode($data['payload'], JSON_THROW_ON_ERROR)) > 2000000, 422, 'Draft exceeds the supported size.');
        $documentId = $data['document_id'] ?? null;

        return DB::transaction(function () use ($uuid, $data, $documentId, $company, $request, $service) {
            if ($documentId) {
                $document = BusinessDocument::where('company_id', $company->id)->lockForUpdate()->findOrFail($documentId);
                abort_unless($document->type === $data['type'], 404);
                app(DocumentRevisionService::class)->assertEditable($document, $request->user(), true);
                app(DocumentRevisionService::class)->assertGeneration($document, $data['document_revision'] ?? null);
            }
            // Reserve once, then lock: two tabs' first saves cannot create a duplicate-key error.
            DB::table('document_recovery_drafts')->upsert([['id' => $uuid, 'company_id' => $company->id, 'user_id' => $request->user()->id,
                'document_id' => $documentId, 'document_revision' => $data['document_revision'] ?? 1, 'type' => $data['type'], 'payload' => '[]', 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]], ['id'], ['id']);
            $draft = DocumentRecoveryDraft::whereKey($uuid)->lockForUpdate()->firstOrFail();
            abort_unless($draft->company_id === $company->id && $draft->user_id === $request->user()->id
                && $draft->type === $data['type'] && $draft->document_id === $documentId, 404);
            abort_unless((int) $draft->document_revision === (int) ($data['document_revision'] ?? 1), 410, 'This form belongs to an earlier document revision.');
            abort_if($draft->consumed_at !== null, 410, 'This form has already been completed.');
            abort_unless($draft->revision === $data['expected_revision'], 409, 'A newer version was saved in another tab. Recover it or save your changes as a separate draft.');
            $draft->update(['payload' => $data['payload'], 'revision' => $draft->revision + 1]);

            return response()->json($service->serialize($draft));
        });
    }
}

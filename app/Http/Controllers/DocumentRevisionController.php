<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\DocumentRevision;
use App\Services\CompanyContext;
use App\Services\DocumentRevisionService;
use Illuminate\Http\Request;

class DocumentRevisionController extends Controller
{
    public function store(Request $request, CompanyContext $context, BusinessDocument $document, DocumentRevisionService $service)
    {
        abort_unless($document->company_id === $context->current($request)->id, 404);
        $data = $request->validate(['expected_revision' => 'required|string|size:64', 'reason' => 'required|string|min:5|max:1000',
            'confirmed' => 'required|accepted', 'idempotency_key' => 'required|uuid']);
        $service->revise($document, $request->user(), $data['expected_revision'], trim($data['reason']), $data['idempotency_key']);

        return redirect('/documents/view/'.$document->id.'/edit')->with('success', 'Previous version archived. Review, approve and sign the revised content separately.');
    }

    public function pdf(Request $request, CompanyContext $context, BusinessDocument $document, int $revision)
    {
        abort_unless($document->company_id === $context->current($request)->id, 404);
        $archive = DocumentRevision::where('company_id', $document->company_id)->where('business_document_id', $document->id)
            ->where('revision_number', $revision)->firstOrFail(['pdf_base64', 'pdf_sha256']);
        $bytes = base64_decode($archive->pdf_base64, true);
        abort_unless(is_string($bytes) && hash_equals($archive->pdf_sha256, hash('sha256', $bytes)), 409, 'The archived document failed its integrity check. Contact your administrator.');
        $name = preg_replace('/[^A-Za-z0-9_-]/', '_', $document->number).'-revision-'.$revision.'-archived.pdf';

        return response($bytes)->header('Content-Type', 'application/pdf')->header('Content-Disposition', 'attachment; filename="'.$name.'"')
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}

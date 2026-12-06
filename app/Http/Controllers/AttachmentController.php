<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\BusinessDocument;
use App\Models\ProcurementQuote;
use App\Models\ProcurementRfq;
use App\Models\QuickTransaction;
use App\Models\StaffExpense;
use App\Services\AttachmentService;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AttachmentController extends Controller
{
    private const PARENTS = [
        'documents' => [BusinessDocument::class, 'documents.create', 'documents.view'],
        'transactions' => [QuickTransaction::class, 'transactions.post', 'transactions.view'],
        'staff-expenses' => [StaffExpense::class, 'staff_expenses.submit', 'staff_expenses.view'],
        'procurement-quotes' => [ProcurementQuote::class, 'procurement.request', 'procurement.view'],
    ];

    public function store(Request $request, CompanyContext $context, AttachmentService $service, string $type, int $id)
    {
        $company = $context->current($request);
        abort_unless(isset(self::PARENTS[$type]), 404);
        [$model, $permission] = self::PARENTS[$type];
        $actor = $request->user();
        $parent = $model::where('company_id', $company->id);
        if ($type === 'procurement-quotes') {
            $attachment = DB::transaction(function () use ($parent, $id, $actor, $request, $service, $company) {
                $quote = $parent->findOrFail($id);
                $rfq = ProcurementRfq::where('company_id', $company->id)->lockForUpdate()->findOrFail($quote->procurement_rfq_id);
                abort_unless($quote->canAttachEvidence($actor) && $rfq->status === 'open', 403);
                abort_if($quote->attachments()->where('company_id', $company->id)->count() >= 20, 422, 'Use no more than 20 attachments per quote.');
                $request->validate(['file' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,webp']);

                return $service->store($company->id, $quote, $request->file('file'), $actor->id);
            });
        } elseif (in_array($type, ['transactions', 'staff-expenses'], true)) {
            $attachment = DB::transaction(function () use ($type, $parent, $id, $actor, $request, $service, $company) {
                $transaction = $parent->lockForUpdate()->findOrFail($id);
                abort_unless($transaction->canAttachEvidence($actor), 403);
                if ($type === 'staff-expenses') {
                    abort_if($transaction->attachments()->where('company_id', $company->id)->count() >= 20, 422, 'Use no more than 20 receipt attachments.');
                }
                $request->validate(['file' => 'required|file|max:10240'.($type === 'staff-expenses' ? '|mimes:pdf,jpg,jpeg,png,webp' : '')]);

                return $service->store($company->id, $transaction, $request->file('file'), $actor->id);
            });
        } else {
            abort_unless($actor->hasPermission($company->id, $permission), 403);
            $document = $parent->findOrFail($id);
            $request->validate(['file' => 'required|file|max:10240']);
            $attachment = $service->store($company->id, $document, $request->file('file'), $actor->id);
        }
        if ($request->expectsJson()) {
            return response()->json(['attachment' => [
                'id' => $attachment->id, 'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type, 'size' => $attachment->size, 'sha256' => $attachment->sha256,
                'download_url' => '/attachments/'.$attachment->id.'/download',
            ]], 201);
        }

        return back()->with('success', 'Evidence attachment stored privately.');
    }

    public function download(Request $request, CompanyContext $context, Attachment $attachment)
    {
        $company = $context->current($request);
        abort_unless((int) $attachment->company_id === $company->id, 404);
        $parent = collect(self::PARENTS)->first(fn ($entry) => $entry[0] === $attachment->attachable_type);
        abort_unless($parent, 404);
        abort_unless($request->user()->hasPermission($company->id, $parent[2]), 403);
        $record = $parent[0]::where('company_id', $company->id)->findOrFail($attachment->attachable_id);
        if ($record instanceof StaffExpense || $record instanceof ProcurementQuote) {
            abort_unless($record->canView($request->user()), 403);
        }
        abort_unless($attachment->disk === 'local'
            && str_starts_with($attachment->path, "companies/{$company->id}/attachments/")
            && ! str_contains($attachment->path, '..')
            && Storage::disk('local')->exists($attachment->path), 404);

        return Storage::disk('local')->download($attachment->path, $attachment->original_name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}

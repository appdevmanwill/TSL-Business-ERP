<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\BusinessDocument;
use App\Models\QuickTransaction;
use App\Services\AttachmentService;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AttachmentController extends Controller
{
    private const PARENTS = [
        'documents' => [BusinessDocument::class, 'documents.create', 'documents.view'],
        'transactions' => [QuickTransaction::class, 'transactions.post', 'transactions.view'],
    ];

    public function store(Request $request, CompanyContext $context, AttachmentService $service, string $type, int $id)
    {
        $company = $context->current($request);
        abort_unless(isset(self::PARENTS[$type]), 404);
        [$model, $permission] = self::PARENTS[$type];
        abort_unless($request->user()->hasPermission($company->id, $permission), 403);
        $parent = $model::where('company_id', $company->id)->findOrFail($id);
        $request->validate(['file' => 'required|file|max:10240']);
        $attachment = $service->store($company->id, $parent, $request->file('file'), $request->user()->id);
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
        abort_unless($parent[0]::where('company_id', $company->id)->whereKey($attachment->attachable_id)->exists(), 404);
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

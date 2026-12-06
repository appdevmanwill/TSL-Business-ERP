<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Services\AuditService;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnnotationController extends Controller
{
    private function target(Request $request, int $company, string $type, int $id): void
    {
        [$model, $permission] = match ($type) {
            'documents' => [BusinessDocument::class, 'documents.view'], 'transactions' => [QuickTransaction::class, 'transactions.view'], 'projects' => [Project::class, 'projects.view'], default => abort(404)
        };
        abort_unless($request->user()->hasPermission($company, $permission), 403);
        $model::where('company_id', $company)->findOrFail($id);
    }

    public function index(Request $request, CompanyContext $context, string $type, int $id)
    {
        $company = $context->current($request)->id;
        $this->target($request, $company, $type, $id);

        return response()->json(DB::table('record_annotations as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $company)->where('a.record_type', $type)->where('a.record_id', $id)
            ->latest('a.id')->paginate(20, ['a.id', 'a.body', 'a.flagged', 'a.status', 'a.created_at', 'a.resolved_at', 'a.user_id', 'u.name as author']))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, CompanyContext $context, string $type, int $id)
    {
        $company = $context->current($request)->id;
        $this->target($request, $company, $type, $id);
        abort_unless($request->user()->hasPermission($company, 'collaboration.comment'), 403);
        $data = $request->validate(['body' => 'required|string|min:2|max:2000', 'flagged' => 'required|boolean']);
        $annotation = DB::transaction(function () use ($data, $company, $type, $id, $request) {
            $annotation = DB::table('record_annotations')->insertGetId($data + ['company_id' => $company, 'record_type' => $type, 'record_id' => $id, 'user_id' => $request->user()->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record('record.comment_added', null, [], ['record_type' => $type, 'record_id' => $id, 'flagged' => $data['flagged']], ['annotation_id' => $annotation], $company, $request->user()->id);

            return $annotation;
        });

        return response()->json(['id' => $annotation], 201);
    }

    public function status(Request $request, CompanyContext $context, int $annotation)
    {
        $company = $context->current($request)->id;
        $data = $request->validate(['status' => 'required|in:open,resolved']);
        DB::transaction(function () use ($request, $company, $annotation, $data) {
            $row = DB::table('record_annotations')->where('company_id', $company)->where('id', $annotation)->lockForUpdate()->first();
            abort_unless($row, 404);
            $this->target($request, $company, $row->record_type, $row->record_id);
            abort_unless(($row->user_id === $request->user()->id && $request->user()->hasPermission($company, 'collaboration.comment')) || $request->user()->hasPermission($company, 'collaboration.moderate'), 403);
            DB::table('record_annotations')->where('id', $annotation)->update($data + ['resolved_by' => $data['status'] === 'resolved' ? $request->user()->id : null, 'resolved_at' => $data['status'] === 'resolved' ? now() : null, 'updated_at' => now()]);
            app(AuditService::class)->record('record.comment_status', null, ['status' => $row->status], $data, ['annotation_id' => $annotation], $company, $request->user()->id);
        });

        return response()->json(['status' => $data['status']]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\PortabilityArtifact;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PortabilityAccess;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreInspection;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PortabilityController extends Controller
{
    public function index(Request $request, CompanyContext $context, PortabilityAccess $access, PrivateArtifacts $files, ?PortabilityArtifact $artifact = null)
    {
        $company = $context->current($request);
        $capabilities = $access->capabilities($request->user(), $company->id);
        abort_unless(in_array(true, $capabilities, true), 403);
        $files->expire($company->id);
        $report = null;
        if ($artifact) {
            $access->artifact($request->user(), $company->id, $artifact, true);
            abort_unless($artifact->kind === 'inspection', 404);
            $report = $artifact->report + ['id' => $artifact->id, 'status' => $artifact->status,
                'report_download_url' => '/admin/settings/portability/inspections/'.$artifact->id.'/report.json'];
            // Internal stale-state digests are not UI vocabulary or portable authority.
            unset($report['target_fingerprint']);
        }
        $artifacts = PortabilityArtifact::where('company_id', $company->id)->where('user_id', $request->user()->id)->latest()->limit(30)->get();

        return Inertia::render('Admin/Portability', ['capabilities' => $capabilities,
            'users' => $capabilities['exportUser'] ? User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))->orderBy('name')->get(['id', 'name']) : [],
            'exports' => $artifacts->where('kind', 'export')->map(fn ($row) => ['id' => $row->id, 'scope' => $row->scope, 'status' => $row->expires_at->isPast() ? 'expired' : $row->status,
                'created_at' => $row->created_at->toIso8601String(), 'expires_at' => $row->expires_at->toIso8601String(), 'counts' => $row->summary['counts'] ?? [], 'bytes' => $row->bytes,
                'download_url' => $row->status === 'ready' && ! $row->expires_at->isPast() && ($capabilities[match ($row->scope) {
                    'own' => 'exportOwn', 'user' => 'exportUser', default => 'exportCompany'
                }] ?? false)
                    ? '/admin/settings/portability/exports/'.$row->id.'/download' : null])->values(),
            'inspections' => $capabilities['viewReport'] && $capabilities['inspect'] ? $artifacts->where('kind', 'inspection')->map(fn ($row) => ['id' => $row->id, 'status' => $row->status,
                'created_at' => $row->created_at->toIso8601String(), 'report_url' => '/admin/settings/portability/inspections/'.$row->id])->values() : [],
            'limits' => ['upload_mb' => min(config('portability.max_archive_bytes'), $this->uploadLimit()) / 1048576, 'max_records' => config('portability.max_records'), 'retention_hours' => config('portability.retention_hours')],
            'currentReport' => $report, 'executionAvailable' => $request->user()->hasPermission($company->id, 'portability.execute')]);
    }

    public function createExport(Request $request, CompanyContext $context, CompanyExport $service, PrivateArtifacts $files)
    {
        $company = $context->current($request);
        $data = $request->validate(['scope' => 'required|in:own,user,company', 'user_id' => 'nullable|integer', 'company_id' => 'prohibited']);
        $files->expire($company->id);
        $service->create($company, $request->user(), $data['scope'], $data['user_id'] ?? null);

        return redirect('/admin/settings/portability')->with('success', 'Your private business archive is ready. Download it below and keep it safe.');
    }

    public function download(Request $request, CompanyContext $context, PortabilityArtifact $artifact, PortabilityAccess $access, PrivateArtifacts $files)
    {
        $company = $context->current($request);
        $access->artifact($request->user(), $company->id, $artifact);
        abort_unless($artifact->kind === 'export', 404);
        if ($artifact->expires_at->isPast()) {
            $files->expire($company->id);
            abort(410, 'This private download expired. Prepare another archive.');
        }
        abort_unless($artifact->status === 'ready', 410);
        $path = $files->absolute($artifact);
        abort_unless(hash_equals($artifact->sha256, hash_file('sha256', $path)), 409, 'The private archive checksum changed. Prepare a new export.');

        return response()->download($path, 'TSL-Business-'.$artifact->scope.'-'.$artifact->id.'.zip', ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function inspect(Request $request, CompanyContext $context, RestoreInspection $service)
    {
        $company = $context->current($request);
        abort_unless($request->user()->hasPermission($company->id, 'portability.inspect') && $request->user()->hasPermission($company->id, 'portability.view_report'), 403);
        $data = $request->validate(['package' => 'required|file|max:'.(int) ceil(config('portability.max_archive_bytes') / 1024), 'company_id' => 'prohibited']);
        $artifact = $service->inspect($company, $request->user(), $data['package']);

        return redirect('/admin/settings/portability/inspections/'.$artifact->id)->with('success', 'Inspection finished. No business records or accounting entries were changed.');
    }

    public function report(Request $request, CompanyContext $context, PortabilityArtifact $artifact, PortabilityAccess $access)
    {
        $company = $context->current($request);
        $access->artifact($request->user(), $company->id, $artifact, true);
        abort_unless($artifact->kind === 'inspection', 404);
        $report = $artifact->report;
        unset($report['target_fingerprint']);

        return response()->streamDownload(fn () => print (json_encode(['format' => 'tsl-business-inspection-report/v1', 'id' => $artifact->id, 'status' => $artifact->status,
            'generated_at' => $artifact->created_at->toIso8601String(), 'company' => $company->only(['name', 'base_currency']), 'actor' => $request->user()->name, 'report' => $report], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'TSL-Inspection-'.$artifact->id.'.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }

    public function plan(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreInspection $service)
    {
        $data = $request->validate(['choices' => 'required|array|max:200', 'choices.*' => 'required|string|max:180', 'acknowledge_foreign' => 'required|accepted']);
        $service->savePlan($context->current($request), $request->user(), $artifact, $data['choices'], true);

        return back()->with('success', 'Dry-run mapping plan saved. 0 business records or journals were created.');
    }

    public function check(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreInspection $service)
    {
        $data = $request->validate(['fingerprint' => 'required|string|size:64']);
        $service->checkPlan($context->current($request), $request->user(), $artifact, $data['fingerprint']);

        return back()->with('success', 'The dry-run plan is still current. Import execution remains unavailable.');
    }

    private function uploadLimit(): int
    {
        $bytes = static function (string $value): int {
            $value = trim($value);
            $number = (int) $value;

            return match (strtolower(substr($value, -1))) {
                'g' => $number * 1073741824, 'm' => $number * 1048576, 'k' => $number * 1024, default => $number > 0 ? $number : PHP_INT_MAX
            };
        };

        return min($bytes(ini_get('upload_max_filesize')), $bytes(ini_get('post_max_size')));
    }
}

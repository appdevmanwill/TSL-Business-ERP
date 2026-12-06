<?php

namespace App\Http\Controllers;

use App\Models\PortabilityArtifact;
use App\Services\CompanyContext;
use App\Services\Portability\RestoreExecution;
use App\Services\Portability\RestoreMapping;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RestoreExecutionController extends Controller
{
    public function rows(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreMapping $mapping)
    {
        $data = $request->validate(['page' => 'nullable|integer|min:1|max:400']);

        return response()->json($mapping->page($context->current($request), $request->user(), $artifact, $data['page'] ?? 1))->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreMapping $mapping)
    {
        $data = $request->validate(['choices' => 'required|array|max:50', 'choices.*' => 'required|string|max:180']);
        $mapping->save($context->current($request), $request->user(), $artifact, $data['choices']);

        return response()->json(['saved' => count($data['choices']), 'business_records_created' => 0]);
    }

    public function prepare(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreExecution $execution)
    {
        $data = $request->validate(['mode' => 'required|in:master,drafts,historical', 'acknowledged' => 'required|accepted']);
        $plan = $execution->prepare($context->current($request), $request->user(), $artifact, $data['mode']);
        unset($plan['choices'], $plan['units'], $plan['target_fingerprint']);

        return response()->json($plan)->header('Cache-Control', 'private, no-store');
    }

    public function execute(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreExecution $execution)
    {
        $data = $request->validate(['fingerprint' => 'required|string|size:64', 'company_name' => 'required|string|max:255', 'confirmed' => 'required|accepted']);
        $report = $execution->step($context->current($request), $request->user(), $artifact, $data['fingerprint'], $data['company_name']);
        unset($report['maps'], $report['target_fingerprint']);

        return response()->json($report)->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $request, CompanyContext $context, PortabilityArtifact $artifact, RestoreMapping $mapping)
    {
        $company = $context->current($request);
        $mapping->authorize($company, $request->user(), $artifact);
        $run = DB::table('portability_import_runs')->where('company_id', $company->id)->where('user_id', $request->user()->id)->where('artifact_id', $artifact->id)->latest('created_at')->first();
        abort_unless($run, 404);
        $report = json_decode($run->report, true, flags: JSON_THROW_ON_ERROR);
        unset($report['maps'], $report['target_fingerprint']);

        return response()->streamDownload(fn () => print (json_encode(['format' => 'tsl-controlled-import-report/v1', 'company' => $company->name, 'report' => $report], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)),
            'TSL-Import-'.$run->id.'.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\FiscalYearService;
use Illuminate\Http\Request;

class FiscalYearController extends Controller
{
    public function close(Request $request, CompanyContext $context, FiscalYearService $service, \App\Models\FiscalYear $year)
    {
        abort_unless($year->company_id === $context->current($request)->id, 404);
        $request->validate(['confirmation' => 'required|in:CLOSE FISCAL YEAR']);
        $service->close($year, $request->user()->id);
        return back()->with('success', 'Fiscal year closed. The close report is available for review.');
    }

    public function report(Request $request, CompanyContext $context, \App\Models\FiscalYear $year)
    {
        abort_unless($year->company_id === $context->current($request)->id, 404);
        $event = \App\Models\AuditEvent::where('company_id', $year->company_id)->where('event', 'fiscal_year.closed')->where('auditable_type', get_class($year))->where('auditable_id', $year->id)->latest('id')->firstOrFail();
        return response()->json($event->metadata['close_report'])->header('Content-Disposition', 'attachment; filename="fiscal-close-'.$year->id.'.json"')->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, CompanyContext $context, FiscalYearService $service)
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on']);
        $service->create($context->current($request)->id, $data['name'], $data['starts_on'], $data['ends_on'], $request->user()->id);

        return back()->with('success', 'Fiscal year and accounting periods created.');
    }
}

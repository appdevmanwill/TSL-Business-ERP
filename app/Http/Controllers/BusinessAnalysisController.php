<?php

namespace App\Http\Controllers;

use App\Services\BusinessAnalysisService;
use App\Services\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BusinessAnalysisController extends Controller
{
    public function __invoke(Request $request, CompanyContext $context, BusinessAnalysisService $analysis)
    {
        $company = $context->current($request);
        $input = $request->validate(['period' => 'nullable|in:month,previous_month,quarter,year,custom', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'as_of' => 'nullable|date_format:Y-m-d']);
        $today = CarbonImmutable::parse($company->localNow()->toDateString());
        [$from, $to] = match ($input['period'] ?? 'year') {
            'month' => [$today->startOfMonth(), $today], 'previous_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [$today->startOfQuarter(), $today], default => [$today->startOfYear(), $today],
        };
        $from = $input['from'] ?? $from->toDateString();
        $to = $input['to'] ?? $to->toDateString();
        validator(['from' => $from, 'to' => $to], ['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from'])->validate();
        $pages = $request->validate(['receivables_page' => 'nullable|integer|min:1|max:40000', 'payables_page' => 'nullable|integer|min:1|max:40000', 'pipeline_page' => 'nullable|integer|min:1|max:40000']);
        $asOf = $input['as_of'] ?? $to;

        return Inertia::render('Reports/BusinessAnalysis', ['from' => $from, 'to' => $to, 'asOf' => $asOf,
            'receivables' => $analysis->aging($company->id, $asOf, 'invoice', null, $pages['receivables_page'] ?? 1), 'payables' => $analysis->aging($company->id, $asOf, 'bill', null, $pages['payables_page'] ?? 1),
            'pipeline' => $analysis->pipeline($company->id, $asOf, null, $pages['pipeline_page'] ?? 1), 'analysis' => $analysis->supplementary($company, $from, $to)]);
    }
}

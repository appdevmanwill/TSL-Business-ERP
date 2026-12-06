<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\DeferredRevenueReport;
use App\Services\RecurringRevenueReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class ContractRevenueReportController extends Controller
{
    public function __invoke(Request $request, CompanyContext $context, RecurringRevenueReport $billing, DeferredRevenueReport $accounting)
    {
        $company = $context->current($request);
        $allowed = [
            'recurring' => $request->user()->hasPermission($company->id, 'billing.view'),
            'deferred' => $request->user()->hasPermission($company->id, 'contracts.view'),
        ];
        abort_unless(in_array(true, $allowed, true), 403);
        $today = $company->localNow()->toDateString();
        $filters = $request->validate(['view' => 'nullable|in:recurring,deferred', 'page' => 'nullable|integer|min:1',
            'as_of' => 'nullable|date_format:Y-m-d|after_or_equal:1001-01-01|before_or_equal:'.$today]);
        $view = $filters['view'] ?? ($allowed['recurring'] ? 'recurring' : 'deferred');
        abort_unless($allowed[$view], 403);
        $asOf = $filters['as_of'] ?? $today;
        $report = DB::transaction(fn () => $view === 'recurring' ? $billing->current($company, $today)
            : $accounting->through($company->id, CarbonImmutable::parse($asOf)));
        $items = $report['schedules'] ?? $report['contracts'] ?? [];
        if ($report !== null) {
            unset($report['schedules'], $report['contracts']);
        }
        $perPage = 25;
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil(count($items) / $perPage)));
        $rows = new LengthAwarePaginator(array_slice($items, ($page - 1) * $perPage, $perPage), count($items), $perPage, $page,
            ['path' => $request->url(), 'query' => ['view' => $view, 'as_of' => $asOf]]);

        return Inertia::render('Reports/ContractRevenue', [
            'view' => $view, 'allowed' => $allowed, 'currency' => $company->base_currency, 'today' => $today,
            'asOf' => $asOf, 'report' => $report, 'rows' => $rows,
        ]);
    }
}

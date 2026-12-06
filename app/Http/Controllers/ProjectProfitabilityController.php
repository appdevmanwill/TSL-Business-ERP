<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\ProjectProfitability;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;

final class ProjectProfitabilityController extends Controller
{
    public function __invoke(Request $request, CompanyContext $context, ProjectProfitability $profitability)
    {
        $company = $context->current($request);
        $filters = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'view' => 'nullable|in:projects,clients', 'search' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1']);
        $today = $company->localNow();
        $to = $filters['to'] ?? $today->toDateString();
        $from = $filters['from'] ?? substr($to, 0, 4).'-01-01';
        validator(['from' => $from, 'to' => $to], ['to' => 'after_or_equal:from'])->validate();
        $view = $filters['view'] ?? 'projects';
        $search = $filters['search'] ?? '';
        $report = $profitability->report($company->id, $from, $to);
        $matching = $search === '' ? $report[$view] : array_values(array_filter($report[$view], fn ($row) => mb_stripos(
            implode(' ', [$row['name'], $row['code'] ?? '', $row['client'] ?? '']), $search) !== false));
        $perPage = 25;
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil(count($matching) / $perPage)));
        $rows = new LengthAwarePaginator(array_slice($matching, ($page - 1) * $perPage, $perPage), count($matching), $perPage, $page,
            ['path' => $request->url(), 'query' => compact('from', 'to', 'view', 'search')]);

        return Inertia::render('Reports/ProjectProfitability', [
            'from' => $from, 'to' => $to, 'view' => $view, 'search' => $search, 'rows' => $rows,
            'summaries' => $report['summaries'],
        ]);
    }
}

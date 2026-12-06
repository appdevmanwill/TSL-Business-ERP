<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Services\BusinessAnalysisService;
use App\Services\CompanyActivity;
use App\Services\CompanyContext;
use App\Services\FinancialHealthService;
use App\Services\FinancialStatementService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __invoke(Request $r, CompanyContext $ctx, FinancialStatementService $fs, FinancialHealthService $h)
    {
        $c = $ctx->current($r);
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $from = $r->input('from', $c->localNow()->startOfYear()->toDateString());
        $to = $r->input('to', $c->localNow()->toDateString());

        $recent = QuickTransaction::where('company_id', $c->id)->where('status', 'posted')->whereDate('transaction_date', '>=', $from)->whereDate('transaction_date', '<=', $to)->orderByDesc('transaction_date')->orderByDesc('id')->paginate(8, ['*'], 'recent_page')->withQueryString();
        $analysis = app(BusinessAnalysisService::class);
        $summary = $analysis->supplementary($c, $from, $to);
        $income = $fs->incomeStatement($c->id, $from, $to);
        $expenseAccounts = $income['exp'];
        usort($expenseAccounts, fn ($a, $b) => $b['balance_minor'] <=> $a['balance_minor']);
        $overview = ['cashCurrencies' => $summary['cash_comparison']['payment_currencies'], 'topExpenses' => array_slice($expenseAccounts, 0, 8), 'receivables' => $r->user()->hasPermission($c->id, 'documents.view') ? $analysis->aging($c->id, $to) : null, 'payables' => $r->user()->hasPermission($c->id, 'documents.view') ? $analysis->aging($c->id, $to, 'bill') : null, 'pipeline' => $r->user()->hasPermission($c->id, 'documents.view') ? $analysis->pipeline($c->id, $to) : null, 'activity' => app(CompanyActivity::class)->page($c, $r->user(), (int) $r->query('activity_page', 1)), 'recentPage' => ['current_page' => $recent->currentPage(), 'last_page' => $recent->lastPage(), 'total' => $recent->total()]];

        return Inertia::render('Dashboard', ['from' => $from, 'to' => $to, 'income' => $income, 'balance' => $fs->balanceSheet($c->id, $to), 'health' => $h->check($c->id, $from, $to),
            'overdue' => $r->user()->hasPermission($c->id, 'documents.view') ? BusinessDocument::with('contact')->where('company_id', $c->id)->where('type', 'invoice')->whereIn('status', ['posted', 'paid'])->where('balance_minor', '>', 0)->whereDate('due_date', '<', $to)->limit(6)->get() : [],
            'recentTransactions' => $r->user()->hasPermission($c->id, 'transactions.view') ? $recent->items() : [], 'projects' => $r->user()->hasPermission($c->id, 'projects.view') ? Project::where('company_id', $c->id)->whereNotIn('status', ['archived', 'cancelled'])->latest()->limit(5)->get() : [], 'businessOverview' => $overview]);
    }
}

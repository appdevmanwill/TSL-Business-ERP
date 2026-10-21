<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\Project;
use App\Models\QuickTransaction;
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

        return Inertia::render('Dashboard', ['from' => $from, 'to' => $to, 'income' => $fs->incomeStatement($c->id, $from, $to), 'balance' => $fs->balanceSheet($c->id, $to), 'health' => $h->check($c->id, $from, $to), 'overdue' => BusinessDocument::with('contact')->where('company_id', $c->id)->where('type', 'invoice')->where('balance_minor', '>', 0)->whereDate('due_date', '<', $c->localNow()->toDateString())->limit(6)->get(), 'recentTransactions' => QuickTransaction::where('company_id', $c->id)->latest('transaction_date')->limit(8)->get(), 'projects' => Project::where('company_id', $c->id)->latest()->limit(5)->get()]);
    }
}

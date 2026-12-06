<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\FinancialHealthService;
use App\Services\FinancialStatementService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ReportController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, FinancialStatementService $fs, FinancialHealthService $h)
    {
        $c = $ctx->current($r);
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $from = $r->input('from', $c->localNow()->startOfYear()->toDateString());
        $to = $r->input('to', $c->localNow()->toDateString());

        return Inertia::render('Reports/Index', ['from' => $from, 'to' => $to, 'income' => $fs->incomeStatement($c->id, $from, $to), 'balance' => $fs->balanceSheet($c->id, $to), 'cashflow' => $fs->cashFlow($c->id, $from, $to), 'trialBalance' => $fs->trialBalance($c->id, $to), 'health' => $h->check($c->id, $from, $to)]);
    }

    public function pdf(Request $r, CompanyContext $ctx, ReportService $s)
    {
        $c = $ctx->current($r);
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $f = $r->input('from', $c->localNow()->startOfYear()->toDateString());
        $t = $r->input('to', $c->localNow()->toDateString());

        return $s->pdf($c, $f, $t)->download('TSL-Management-Accounts-'.$t.'.pdf');
    }

    public function xlsx(Request $r, CompanyContext $ctx, ReportService $s)
    {
        $c = $ctx->current($r);
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $f = $r->input('from', $c->localNow()->startOfYear()->toDateString());
        $t = $r->input('to', $c->localNow()->toDateString());
        $p = $this->exportPath('xlsx');
        $s->xlsx($c, $f, $t, $p);

        return response()->download($p, 'TSL-Management-Accounts-'.$t.'.xlsx')->deleteFileAfterSend(true);
    }

    public function csv(Request $r, CompanyContext $ctx, ReportService $s)
    {
        $c = $ctx->current($r);
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $f = $r->input('from', $c->localNow()->startOfYear()->toDateString());
        $t = $r->input('to', $c->localNow()->toDateString());
        $p = $this->exportPath('csv');
        $s->csv($c, $f, $t, $p);

        return response()->download($p, 'TSL-Trial-Balance-'.$t.'.csv')->deleteFileAfterSend(true);
    }

    private function exportPath(string $extension): string
    {
        $directory = storage_path('app/private');
        File::ensureDirectoryExists($directory);

        return $directory.'/report-'.Str::uuid().'.'.$extension;
    }
}

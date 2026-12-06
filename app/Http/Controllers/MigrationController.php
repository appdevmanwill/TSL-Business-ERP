<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\MigrationItem;
use App\Models\MigrationJob;
use App\Services\CompanyContext;
use App\Services\JournalService;
use App\Services\MigrationStudioService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class MigrationController extends Controller
{
    public function index(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);

        return Inertia::render('Migration/Index', ['jobs' => MigrationJob::withCount('items')->where('company_id', $c->id)->latest()->get()]);
    }

    public function upload(Request $r, CompanyContext $ctx, MigrationStudioService $s)
    {
        $c = $ctx->current($r);
        $r->validate(['file' => 'required|file|extensions:xlsx,xls,ods,csv,tsv,docx,pdf|max:51200']);
        $j = $s->analyse($c->id, $r->file('file'), $r->user()->id);

        return redirect('/migration/'.$j->uuid);
    }

    public function show(Request $r, CompanyContext $ctx, MigrationStudioService $s, string $uuid)
    {
        $c = $ctx->current($r);
        $j = MigrationJob::with('items.mappedAccount')->where('company_id', $c->id)->where('uuid', $uuid)->firstOrFail();

        return Inertia::render('Migration/Show', ['job' => $j, 'validation' => $s->validation($j), 'accounts' => Account::where('company_id', $c->id)->orderBy('code')->get()]);
    }

    public function map(Request $r, CompanyContext $ctx, MigrationItem $item)
    {
        $c = $ctx->current($r);
        abort_unless(MigrationJob::where('company_id', $c->id)->whereKey($item->migration_job_id)->exists(), 404);
        $accountId = $r->validate(['mapped_account_id' => 'required|integer'])['mapped_account_id'];
        DB::transaction(function () use ($c, $item, $accountId) {
            $job = MigrationJob::where('company_id', $c->id)->lockForUpdate()->findOrFail($item->migration_job_id);
            abort_unless($job->status === 'review', 409);
            abort_unless(Account::where('company_id', $c->id)->where('active', true)->whereKey($accountId)->exists(), 422);
            $item->update(['mapped_account_id' => $accountId, 'validation_status' => 'mapped', 'confidence' => 1]);
        });

        return back();
    }

    public function import(Request $r, CompanyContext $ctx, MigrationStudioService $s, JournalService $l, string $uuid)
    {
        $c = $ctx->current($r);
        $j = MigrationJob::where('company_id', $c->id)->where('uuid', $uuid)->firstOrFail();
        $d = $r->validate(['date' => 'required|date', 'confirmation' => 'required|in:IMPORT HISTORICAL BALANCES']);
        $s->import($j, $d['date'], $r->user()->id, $l);

        return back()->with('success','Historical balances imported.');
    }
}

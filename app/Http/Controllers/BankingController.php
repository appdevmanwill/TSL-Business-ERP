<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankTransaction;
use App\Services\BankImportService;
use App\Services\CompanyContext;
use App\Services\Money;
use App\Services\ReconciliationService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BankingController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, ReconciliationService $rec)
    {
        $c = $ctx->current($r);
        $filters = $r->validate(['period_end' => 'nullable|date_format:Y-m-d']);
        $balanceDate = $filters['period_end'] ?? $c->localNow()->toDateString();
        $banks = BankAccount::where('company_id', $c->id)->get()->map(fn ($b) => $b->setAttribute('ledger_balance_minor', $rec->ledgerBalance($b, $balanceDate)));
        $requested = $r->integer('bank_account');
        $selected = $banks->contains('id', $requested) ? $requested : $banks->first()?->id;

        return Inertia::render('Banking/Index', ['bankAccounts' => $banks, 'selected' => $selected, 'balanceDate' => $balanceDate,
            'selectedReconciliation' => $selected ? BankReconciliation::where('bank_account_id', $selected)->whereDate('period_end', $balanceDate)->first() : null,
            'transactions' => $selected ? BankTransaction::where('bank_account_id', $selected)->latest('transaction_date')->paginate(50)->withQueryString() : null,
            'ledgerAccounts' => Account::where('company_id', $c->id)->whereIn('subtype', ['bank', 'cash'])->get()]);
    }

    public function storeBank(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);
        $d = $r->validate(['ledger_account_id' => 'required|integer', 'name' => 'required|string', 'bank_name' => 'nullable|string', 'account_number' => 'nullable|string', 'currency' => 'required|string|size:3']);
        abort_unless(Account::where('company_id', $c->id)->whereIn('subtype', ['bank', 'cash'])->whereKey($d['ledger_account_id'])->exists(), 422);
        if ($d['currency'] !== $c->base_currency) {
            throw new \DomainException('Foreign-currency statement reconciliation is not supported; use the functional currency.');
        }BankAccount::create($d + ['company_id' => $c->id]);

        return back()->with('success', 'Bank added.');
    }

    public function import(Request $r, CompanyContext $ctx, BankImportService $svc, BankAccount $bank)
    {
        $c = $ctx->current($r);
        abort_unless($bank->company_id === $c->id, 404);
        $r->validate(['file' => 'required|file|max:20480']);
        $x = $svc->import($bank, $r->file('file'));

        return back()->with('success', "Imported {$x['imported']} rows; {$x['duplicates']} duplicates skipped.");
    }

    public function reconcile(Request $r, CompanyContext $ctx, ReconciliationService $svc, BankAccount $bank)
    {
        $c = $ctx->current($r);
        abort_unless($bank->company_id === $c->id, 404);
        $d = $r->validate(['period_end' => 'required|date_format:Y-m-d', 'statement_balance' => 'required|numeric']);
        $svc->reconcile($bank, $d['period_end'], Money::fromDecimal($d['statement_balance']), $r->user()->id);

        return redirect('/banking?'.http_build_query(['bank_account' => $bank->id, 'period_end' => $d['period_end']]))
            ->with('success', 'Reconciliation calculated. Review the saved statement, ledger balance and difference below.');
    }
}

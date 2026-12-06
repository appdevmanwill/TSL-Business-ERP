<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankTransaction;
use App\Services\AuditService;
use App\Services\BankImportService;
use App\Services\BankOperations;
use App\Services\BankStatementMatching;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\Money;
use App\Services\ReconciliationService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class BankingController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, ReconciliationService $rec, DocumentSettingsService $settings, BankOperations $operations, BankStatementMatching $matching)
    {
        $c = $ctx->current($r);
        $filters = $r->validate(['period_end' => 'nullable|date_format:Y-m-d',
            'match_row' => 'nullable|integer|min:1', 'match_date' => 'nullable|date_format:Y-m-d',
            'match_mode' => 'nullable|in:single,group', 'match_from' => 'nullable|date_format:Y-m-d']);
        $balanceDate = $filters['period_end'] ?? $c->localNow()->toDateString();
        $banks = $rec->profiles($c, $balanceDate);
        $requested = $r->integer('bank_account');
        $bank = $banks->firstWhere('id', $requested) ?? $banks->first();
        $selected = $bank?->id;
        $valuation = null;
        if ($bank && $bank->currency !== $c->base_currency && $r->user()->hasPermission($c->id, 'banking.reconcile')
            && $r->user()->hasPermission($c->id, 'journals.post')) {
            try {
                if ($bank->reconciliation_blocker !== null) {
                    throw new DomainException($bank->reconciliation_blocker);
                }
                $valuation = ['preview' => $operations->valuationPreview($c, $bank, $balanceDate)];
            } catch (DomainException $e) {
                $valuation = ['message' => $e->getMessage()];
            }
        }
        $match = null;
        if ($bank && $bank->reconciliation_blocker === null && ! empty($filters['match_row']) && $r->user()->hasPermission($c->id, 'banking.reconcile')) {
            $row = BankTransaction::where('bank_account_id', $bank->id)->findOrFail($filters['match_row']);
            $date = $filters['match_date'] ?? $row->transaction_date->toDateString();
            $grouped = ($filters['match_mode'] ?? null) === 'group';
            $from = $grouped ? ($filters['match_from'] ?? $date) : $date;
            $match = ['row' => $row, 'date' => $date, 'from' => $from, 'grouped' => $grouped] + ($row->status === 'unmatched'
                ? $matching->search($c, $bank, $row, $from, $date, $grouped) : ['lines' => $matching->linkedLines($c, $bank, $row), 'more' => false]);
        }

        return Inertia::render('Banking/Index', ['bankAccounts' => $banks, 'selected' => $selected, 'balanceDate' => $balanceDate,
            'selectedReconciliation' => $selected ? BankReconciliation::where('bank_account_id', $selected)->whereDate('period_end', $balanceDate)->first() : null,
            'transactions' => $selected ? BankTransaction::where('bank_account_id', $selected)->latest('transaction_date')->paginate(50)->withQueryString() : null,
            'ledgerAccounts' => BankAccount::availableLedgers($c->id)->get(['id', 'code', 'name']),
            'bankCurrencies' => $settings->enabledCurrencies($c->id), 'closingValuation' => $valuation,
            'today' => $c->localNow()->toDateString(), 'statementMatch' => $match]);
    }

    public function storeBank(Request $r, CompanyContext $ctx, AuditService $audit, DocumentSettingsService $settings)
    {
        $c = $ctx->current($r);
        $d = $r->validate(['ledger_account_id' => 'required|integer', 'name' => 'required|string', 'bank_name' => 'nullable|string', 'account_number' => 'nullable|string', 'currency' => 'required|string|size:3']);
        if (! in_array($d['currency'], $settings->enabledCurrencies($c->id), true)) {
            throw new DomainException('Enable this currency in Currency & Exchange Rates before adding a bank profile.');
        }
        DB::transaction(function () use ($c, $d, $r, $audit) {
            $bank = BankAccount::create($d + ['company_id' => $c->id]);
            $audit->record('company.bank.created', $bank, after: $bank->only(['name', 'bank_name', 'currency', 'ledger_account_id']),
                companyId: $c->id, userId: $r->user()->id, r: $r);
        });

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

    public function transfer(Request $r, CompanyContext $ctx, BankOperations $operations)
    {
        $c = $ctx->current($r);
        $d = $r->validate([
            'date' => 'required|date_format:Y-m-d', 'from_bank' => 'required|integer', 'to_bank' => 'required|integer|different:from_bank',
            'sent' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'received' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'conversion_value' => ['nullable', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'reference' => 'required|string|max:200', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $journal = $operations->transfer($c, $d['date'], (int) $d['from_bank'], (int) $d['to_bank'],
            Money::fromDecimal($d['sent']), Money::fromDecimal($d['received']),
            isset($d['conversion_value']) ? Money::fromDecimal($d['conversion_value']) : null, $d['reference'], $r->user()->id);

        return redirect('/banking?'.http_build_query(['bank_account' => $d['to_bank'], 'period_end' => $d['date']]))
            ->with('success', 'Bank transfer posted as '.$journal->entry_no.'.');
    }

    public function revalue(Request $r, CompanyContext $ctx, BankOperations $operations, BankAccount $bank)
    {
        $c = $ctx->current($r);
        abort_unless($bank->company_id === $c->id, 404);
        $d = $r->validate([
            'date' => 'required|date_format:Y-m-d', 'revision' => 'required|string|size:64',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $journal = $operations->revalue($c, $bank->id, $d['date'], $d['revision'], $r->user()->id);

        return redirect('/banking?'.http_build_query(['bank_account' => $bank->id, 'period_end' => $d['date']]))
            ->with('success', $journal ? 'Bank revaluation posted as '.$journal->entry_no.'.' : 'The bank carrying amount already matches the closing rate.');
    }

    public function matchStatement(Request $r, CompanyContext $ctx, BankStatementMatching $matching, BankAccount $bank, BankTransaction $transaction)
    {
        $c = $ctx->current($r);
        abort_unless($bank->company_id === $c->id && $transaction->bank_account_id === $bank->id, 404);
        $data = $r->validate([
            'line_id' => 'required_without:line_ids|prohibits:line_ids|nullable|integer|min:1',
            'line_ids' => 'required_without:line_id|prohibits:line_id|nullable|array|min:2|max:'.BankStatementMatching::MAX_LINES,
            'line_ids.*' => 'required|integer|min:1|distinct',
            'period_end' => 'required|date_format:Y-m-d', 'confirmed' => 'accepted',
        ]);
        $matching->match($c, $bank, $transaction, $data['line_ids'] ?? (int) $data['line_id'], $r->user()->id);

        return redirect('/banking?'.http_build_query(['bank_account' => $bank->id, 'period_end' => $data['period_end']]))
            ->with('success', isset($data['line_ids']) ? 'Statement row matched to the selected journal lines.' : 'Statement row matched to the posted journal.');
    }

    public function unmatchStatement(Request $r, CompanyContext $ctx, BankStatementMatching $matching, BankAccount $bank, BankTransaction $transaction)
    {
        $c = $ctx->current($r);
        abort_unless($bank->company_id === $c->id && $transaction->bank_account_id === $bank->id, 404);
        $data = $r->validate(['reason' => 'required|string|min:8|max:500', 'period_end' => 'required|date_format:Y-m-d']);
        $matching->unmatch($c, $bank, $transaction, $data['reason'], $r->user()->id);

        return redirect('/banking?'.http_build_query(['bank_account' => $bank->id, 'period_end' => $data['period_end']]))
            ->with('success', 'Statement match removed. The journal remains posted.');
    }
}

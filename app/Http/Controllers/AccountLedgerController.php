<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AccountLedgerController extends Controller
{
    public function __invoke(Request $request, CompanyContext $context, Account $account)
    {
        $c = $context->current($request);
        abort_unless($account->company_id === $c->id, 404);
        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $to = $data['to'] ?? $c->localNow()->toDateString();
        $from = $data['from'] ?? null;
        $query = DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->where('j.company_id', $c->id)->where('j.status', 'posted')->where('l.account_id', $account->id)->whereDate('j.entry_date', '<=', $to);
        $sign = $account->normal_balance === 'credit' ? 'l.credit_minor-l.debit_minor' : 'l.debit_minor-l.credit_minor';
        $opening = $from ? SupportedMinor::amount((clone $query)->whereDate('j.entry_date', '<', $from)->sum(DB::raw($sign))) : 0;
        if ($from) {
            $query->whereDate('j.entry_date', '>=', $from);
        }
        $movement = SupportedMinor::amount((clone $query)->sum(DB::raw($sign)));
        $rows = $query->orderBy('j.entry_date')->orderBy('l.id')->paginate(50, ['j.id as journal_id', 'j.entry_no', 'j.entry_date', 'j.description', 'j.source_type', 'j.source_id', 'l.id', 'l.debit_minor', 'l.credit_minor', 'l.memo'])->withQueryString();
        $rows->through(function ($row) use ($request, $c) {
            $row->debit_minor = SupportedMinor::amount($row->debit_minor);
            $row->credit_minor = SupportedMinor::amount($row->credit_minor);
            $row->url = match (true) {
                $row->source_type === 'business_document' && $request->user()->hasPermission($c->id, 'documents.view') => '/documents/view/'.$row->source_id,in_array($row->source_type, ['quick_transaction', 'quick_transaction_reversal'], true) && $request->user()->hasPermission($c->id, 'transactions.view') => '/transactions/'.$row->source_id,default => null
            };

            return $row;
        });

        return Inertia::render('Reports/AccountLedger', ['account' => $account->only(['id', 'code', 'name', 'normal_balance', 'type']), 'from' => $from, 'to' => $to, 'opening' => $opening, 'movement' => $movement, 'closing' => SupportedMinor::sum([$opening, $movement]), 'lines' => $rows]);
    }
}

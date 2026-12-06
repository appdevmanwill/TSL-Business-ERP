<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\JournalLine;
use App\Services\CompanyContext;
use App\Services\CurrentTaxPostings;
use App\Services\DeferredTaxReviews;
use Illuminate\Http\Request;

class LedgerEvidenceController extends Controller
{
    public function __invoke(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $data = $request->validate(['metric' => 'required|in:revenue,expenses,profit,assets,cash,cost_of_sales,gross_profit,operating_expenses', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $from = $data['from'] ?? $company->localNow()->startOfYear()->toDateString();
        $to = $data['to'] ?? $company->localNow()->toDateString();
        $query = JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.company_id', $company->id)->where('accounts.company_id', $company->id)->where('journal_entries.status', 'posted')->whereDate('journal_entries.entry_date', '<=', $to);
        $metric = $data['metric'];
        if (in_array($metric, ['assets', 'cash'], true)) {
            $query->where('accounts.type', 'asset');
            if ($metric === 'cash') {
                $query->whereIn('accounts.subtype', ['cash', 'bank']);
            }
        } else {
            $query->whereDate('journal_entries.entry_date', '>=', $from)->whereIn('accounts.type', match ($metric) {
                'revenue' => ['income', 'other_income'], 'expenses' => ['expense', 'cost_of_sales'],
                'profit' => ['income', 'other_income', 'expense', 'cost_of_sales'],
                'cost_of_sales' => ['cost_of_sales'], 'gross_profit' => ['income', 'cost_of_sales'],
                'operating_expenses' => ['expense'],
            });
            if ($metric === 'operating_expenses') {
                $query->where(fn ($filter) => $filter->whereNull('accounts.subtype')->orWhereNotIn('accounts.subtype',
                    [CurrentTaxPostings::ACCOUNTS['expense'], DeferredTaxReviews::ACCOUNTS['expense']]));
            }
        }
        $sign = in_array($metric, ['revenue', 'profit', 'gross_profit'], true) ? 'journal_lines.credit_minor-journal_lines.debit_minor' : 'journal_lines.debit_minor-journal_lines.credit_minor';
        $aggregate = (clone $query)->selectRaw("COALESCE(SUM({$sign}),0) value, COALESCE(SUM(journal_lines.debit_minor),0) debit, COALESCE(SUM(journal_lines.credit_minor),0) credit")->first();
        SupportedMinor::amount($aggregate->debit);
        SupportedMinor::amount($aggregate->credit);
        $total = SupportedMinor::amount($aggregate->value);
        $lines = $query->orderBy('journal_entries.entry_date')->orderBy('journal_lines.id')->paginate(50, [
            'journal_lines.id', 'journal_entries.id as journal_id', 'journal_entries.entry_no', 'journal_entries.entry_date', 'journal_entries.description', 'journal_entries.source_type', 'journal_entries.source_id',
            'accounts.id as account_id', 'accounts.code', 'accounts.name as account_name', 'journal_lines.debit_minor', 'journal_lines.credit_minor', 'journal_lines.memo',
        ])->withQueryString();
        $lines->through(function ($line) {
            $line->debit_minor = SupportedMinor::amount($line->debit_minor);
            $line->credit_minor = SupportedMinor::amount($line->credit_minor);

            return $line;
        });

        return response()->json(['metric' => $metric, 'currency' => $company->base_currency, 'from' => in_array($metric, ['assets', 'cash'], true) ? null : $from, 'to' => $to, 'total_minor' => $total, 'calculation' => str_replace('journal_lines.', '', $sign), 'lines' => $lines, 'ai_used' => false]);
    }
}

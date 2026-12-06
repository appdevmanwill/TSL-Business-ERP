<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountingActionRequest;
use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\AccountingActionReview;
use App\Services\AuditService;
use App\Services\BankCloseValuations;
use App\Services\CloseService;
use App\Services\CompanyContext;
use App\Services\FinancialDimensions;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AccountingController extends Controller
{
    public function index(Request $request, CompanyContext $context, FinancialStatementService $statements, AccountingActionReview $review)
    {
        $company = $context->current($request);
        $data = $request->validate(['to' => 'nullable|date_format:Y-m-d']);
        $to = $data['to'] ?? $company->localNow()->toDateString();

        return Inertia::render('Accounting/Index', [
            'actionReviewRequired' => $review->required($company->id),
            'accounts' => Account::where('company_id', $company->id)->orderBy('code')->get(),
            'journals' => JournalEntry::where('company_id', $company->id)->with('lines.account')->latest('entry_date')->paginate(25),
            'trialBalance' => $statements->trialBalance($company->id, $to),
            'periods' => AccountingPeriod::where('company_id', $company->id)->get(),
            'to' => $to,
            'fiscalYears' => FiscalYear::where('company_id', $company->id)->orderBy('starts_on')->get(),
            'dimensionOptions' => app(FinancialDimensions::class)->options($company->id),
        ]);
    }

    public function account(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('accounts', 'code')->where('company_id', $company->id)],
            'name' => 'required|string|max:255',
            'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'other_income', 'expense', 'cost_of_sales'])],
            'subtype' => 'nullable|string|max:64',
            'normal_balance' => 'required|in:debit,credit',
        ]);
        DB::transaction(function () use ($data, $company, $request, $audit) {
            $account = Account::create($data + ['company_id' => $company->id]);
            $audit->record('account.created', $account, after: $data, companyId: $company->id, userId: $request->user()->id, r: $request);
        });

        return back()->with('success', 'Account created.');
    }

    public function journal(Request $request, CompanyContext $context, JournalService $service)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d', 'description' => 'required|string|max:255',
            'lines' => 'required|array|min:2|max:500',
            'lines.*.account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $company->id)->where('active', true)],
            'lines.*.debit' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'lines.*.credit' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'lines.*.memo' => 'nullable|string|max:255',
        ] + array_fill_keys(array_map(fn ($field) => 'lines.*.'.$field, FinancialDimensions::FIELDS), 'nullable|integer|min:1'));
        $lines = collect($data['lines'])->map(fn ($line) => [
            'account_id' => $line['account_id'],
            'debit_minor' => Money::fromDecimal($line['debit'] ?? 0),
            'credit_minor' => Money::fromDecimal($line['credit'] ?? 0),
            'memo' => $line['memo'] ?? null,
        ] + app(FinancialDimensions::class)->attributes($company->id, $line))->all();
        $service->post($company->id, $data['date'], $data['description'], $lines, 'manual_journal', null, $request->user()->id, ['enforce_control_accounts' => true]);

        return back()->with('success', 'Journal posted.');
    }

    public function reverse(Request $request, CompanyContext $context, JournalService $service, JournalEntry $journal, AccountingActionReview $review)
    {
        $company = $context->current($request);
        abort_unless($journal->company_id === $company->id, 404);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:8|max:500']);
        if ($request->boolean('request_review') || $review->required($company->id)) {
            $review->submit($journal, AccountingActionRequest::JOURNAL_REVERSAL, $request->user(), $data['date'], $data['reason']);

            return redirect('/accounting/action-review')->with('success', 'Journal reversal sent for independent review.');
        }
        $service->reverse($journal, $data['date'], $data['reason'], $request->user()->id);

        return back()->with('success', 'Reversal journal posted.');
    }

    public function close(Request $request, CompanyContext $context, CloseService $service, AccountingActionReview $review, BankCloseValuations $bankClose)
    {
        $company = $context->current($request);
        $periods = AccountingPeriod::where('company_id', $company->id)->get();
        foreach ($periods as $period) {
            $service->initialise($period);
        }
        $periods->load('checklist');
        $selected = $periods->firstWhere('id', $request->integer('period')) ?? $periods->first();
        $actor = $request->user();
        $canPostValuations = $actor->hasPermission($company->id, 'banking.reconcile') && $actor->hasPermission($company->id, 'journals.post');
        $valuations = $selected?->status === 'open' ? $bankClose->assess($company, $selected) : null;
        if ($valuations && ! $canPostValuations && ! $actor->hasPermission($company->id, 'banking.view')) {
            $valuations['rows'] = [];
        }

        return Inertia::render('Accounting/Close', ['periods' => $periods,
            'fiscalYears' => FiscalYear::where('company_id', $company->id)->orderBy('starts_on')->get(),
            'initialPeriod' => $selected?->id, 'bankValuations' => $valuations, 'canPostBankValuations' => $canPostValuations,
            'actionReviewRequired' => $review->required($company->id)]);
    }

    public function revalueBanks(Request $request, CompanyContext $context, BankCloseValuations $bankClose, AccountingPeriod $period)
    {
        $company = $context->current($request);
        abort_unless($period->company_id === $company->id, 404);
        $data = $request->validate(['revision' => ['required', 'regex:/^[a-f0-9]{64}$/D'], 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $posted = $bankClose->post($company, $period, $request->user(), $data['revision']);

        return redirect('/accounting/close?period='.$period->id)->with('success', $posted === 1 ? 'One bank valuation posted.'
            : ($posted > 1 ? "{$posted} bank valuations posted." : 'The reviewed bank valuations already agree.'));
    }

    public function checklist(Request $request, CompanyContext $context, CloseService $service, AccountingPeriod $period)
    {
        $company = $context->current($request);
        abort_unless($period->company_id === $company->id, 404);
        $data = $request->validate([
            'key' => ['required', Rule::in(array_keys(CloseService::ITEMS))],
            'completed' => 'required|boolean', 'evidence' => 'nullable|string|max:5000',
        ]);
        $service->checklist($period, $data['key'], (bool) $data['completed'], $request->user()->id, $data['evidence'] ?? null);

        return back()->with('success', 'Close review updated.');
    }

    public function lock(Request $request, CompanyContext $context, CloseService $service, AccountingPeriod $period)
    {
        $company = $context->current($request);
        abort_unless($period->company_id === $company->id, 404);
        $service->lock($period, $request->user()->id);

        return back()->with('success', 'Period locked.');
    }

    public function reopen(Request $request, CompanyContext $context, CloseService $service, AccountingPeriod $period, AccountingActionReview $review)
    {
        $company = $context->current($request);
        abort_unless($period->company_id === $company->id, 404);
        if ($request->boolean('request_review') || $review->required($company->id)) {
            $data = $request->validate(['reason' => 'required|string|min:8|max:500', 'confirmed' => 'required|accepted']);
            $review->submit($period, AccountingActionRequest::PERIOD_REOPEN, $request->user(), null, $data['reason']);

            return redirect('/accounting/action-review')->with('success', 'Period reopening sent for independent review.');
        }
        $service->reopen($period, $request->user()->id);

        return back()->with('success', 'Period reopened. Review the close checklist again.');
    }
}

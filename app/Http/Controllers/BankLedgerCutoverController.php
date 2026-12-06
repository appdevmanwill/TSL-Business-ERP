<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLedgerCutover;
use App\Services\BankLedgerCutovers;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class BankLedgerCutoverController extends Controller
{
    public function index(Request $request, CompanyContext $context, BankLedgerCutovers $cutovers)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $canPrepare = $cutovers->canPrepare($company, $actor);
        $canReview = $cutovers->canReview($company, $actor);
        $history = BankLedgerCutover::where('company_id', $company->id);
        $pendingSources = (clone $history)->whereNotNull('pending_account_id')->pluck('pending_account_id');
        $pools = $canPrepare ? BankAccount::profilesWithLedger($company->id)->groupBy('ledger_account_id')
            ->reject(fn ($banks, $account) => $pendingSources->contains($account) || $banks->count() < 2
                || $banks->contains(fn (BankAccount $bank) => $bank->currency !== $company->base_currency || $bank->ledger_opened_on))
            ->map(function ($banks, $account) use ($company) {
                $balance = DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
                    ->where('journal.company_id', $company->id)->where('journal.status', 'posted')->where('line.account_id', $account)
                    ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS balance')->value('balance');

                return ['id' => (int) $account, 'label' => $banks->first()->ledger_label, 'balance_minor' => SupportedMinor::amount($balance),
                    'banks' => $banks->map(fn (BankAccount $bank) => $bank->only(['id', 'name', 'active']))->all()];
            })->values() : [];

        return Inertia::render('Banking/LedgerCutovers', ['pools' => $pools, 'canPrepare' => $canPrepare,
            'today' => $company->localNow()->toDateString(), 'currency' => $company->base_currency,
            'destinations' => $canPrepare ? BankAccount::availableLedgers($company->id)
                ->whereNotExists(fn ($journal) => $journal->selectRaw('1')->from('journal_lines')->whereColumn('journal_lines.account_id', 'accounts.id'))
                ->get(['id', 'code', 'name']) : [],
            'history' => $history->with(['allocations', 'source:id,code,name', 'journal:id,entry_no'])->latest('id')->paginate(12)->withQueryString()
                ->through(fn (BankLedgerCutover $cutover) => $cutover->toArray() + [
                    'canReview' => $canReview && $cutover->status === 'pending' && $cutover->prepared_by && $cutover->prepared_by !== $actor->id,
                ]),
            'bankNames' => BankAccount::where('company_id', $company->id)->pluck('name', 'id'),
            'ledgerLabels' => Account::where('company_id', $company->id)->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])
                ->get(['id', 'code', 'name'])->mapWithKeys(fn (Account $account) => [$account->id => $account->code.' · '.$account->name]),
        ]);
    }

    public function store(Request $request, CompanyContext $context, BankLedgerCutovers $cutovers, Account $source)
    {
        $company = $context->current($request);
        abort_unless($source->company_id === $company->id, 404);
        $amount = ['required', 'regex:/^-?\d{1,14}(?:\.\d{1,2})?$/D'];
        $data = $request->validate([
            'effective_on' => 'required|date_format:Y-m-d', 'reference' => 'required|string|min:3|max:160',
            'retained_balance' => $amount, 'retained_evidence' => 'nullable|string|min:3|max:200',
            'allocations' => 'required|array|min:2|max:50', 'allocations.*' => 'array:bank_account_id,target_account_id,opening_balance,statement_reference',
            'allocations.*.bank_account_id' => 'required|integer|min:1|distinct', 'allocations.*.target_account_id' => 'required|integer|min:1|distinct',
            'allocations.*.opening_balance' => $amount, 'allocations.*.statement_reference' => 'required|string|min:3|max:200',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $cutovers->prepare($company, $request->user(), $source, $data);

        return redirect('/banking/ledger-cutovers')->with('success', 'Bank ledger cutover submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, BankLedgerCutovers $cutovers, BankLedgerCutover $cutover)
    {
        $company = $context->current($request);
        abort_unless($cutover->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted',
            'note' => 'required_if:decision,decline|nullable|string|min:8|max:500']);
        $cutovers->review($company, $request->user(), $cutover, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Bank ledger cutover decision recorded.');
    }
}

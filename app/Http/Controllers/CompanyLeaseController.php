<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\CompanyLease;
use App\Models\Contact;
use App\Models\LeasePayment;
use App\Services\CompanyContext;
use App\Services\LeaseAccounting;
use App\Services\LeasePayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class CompanyLeaseController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $canPrepare = $request->user()->hasPermission($company->id, 'assets.manage');
        $filter = $request->validate(['source' => 'nullable|string|max:60']);
        $sources = [];
        if ($canPrepare) {
            $query = DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $company->id)->where('a.company_id', $company->id)
                ->where('a.active', true)->where('a.subtype', 'lease_initial_clearing')->where('j.status', 'posted')->where('j.source_type', 'manual_journal')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('lease_initial_costs as c')->whereColumn('c.claimed_line_id', 'l.id'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as r')->where('r.status', 'posted')->whereColumn('r.reverses_entry_id', 'j.id'));
            if (($filter['source'] ?? '') !== '') {
                $term = '%'.str_replace(['!', '_', '%'], ['!!', '!_', '!%'], $filter['source']).'%';
                $query->where(fn ($match) => $match->whereRaw("j.entry_no LIKE ? ESCAPE '!'", [$term])->orWhereRaw("j.description LIKE ? ESCAPE '!'", [$term]));
            }
            $sources = $query->orderByDesc('j.entry_date')->orderByDesc('l.id')->limit(100)
                ->get(['l.id', 'l.account_id', 'l.debit_minor', 'l.credit_minor', 'j.entry_no', 'j.entry_date', 'j.description']);
        }

        return Inertia::render('Assets/LeaseRegister', [
            'leases' => CompanyLease::where('company_id', $company->id)->latest('id')->paginate(25)->withQueryString(),
            'suppliers' => $canPrepare ? Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])
                ->orderBy('name')->get(['id', 'name']) : [],
            'accounts' => $canPrepare ? Account::where('company_id', $company->id)->where('active', true)
                ->whereIn('subtype', array_column(LeaseAccounting::ACCOUNT_ROLES, 0))->orderBy('code')
                ->get(['id', 'name', 'code', 'type', 'subtype', 'normal_balance']) : [],
            'accountRoles' => LeaseAccounting::ACCOUNT_ROLES, 'canPrepare' => $canPrepare, 'openingEvidence' => $sources, 'filter' => $filter,
        ]);
    }

    public function show(Request $request, CompanyContext $context, CompanyLease $lease)
    {
        $company = $context->current($request);
        abort_unless($lease->company_id === $company->id, 404);
        $actor = $request->user();
        $today = $company->localNow()->toDateString();
        $nextYear = $company->localNow()->addYearNoOverflow()->toDateString();
        $pending = $lease->payments()->where('status', 'pending')->with('allocations')->first();
        $remaining = ['due' => 0, 'next_year' => 0, 'later' => 0];
        foreach ($lease->periods()->whereColumn('paid_minor', '<', 'payment_minor')->get() as $item) {
            $bucket = $item->due_on->toDateString() <= $today ? 'due' : ($item->due_on->toDateString() <= $nextYear ? 'next_year' : 'later');
            $remaining[$bucket] = SupportedMinor::sum([$remaining[$bucket], $item->payment_minor - $item->paid_minor]);
        }
        $canPreparePayment = $lease->status === 'active' && ! $pending && $remaining['due'] > 0 && $actor->hasPermission($company->id, 'payments.prepare');

        return Inertia::render('Assets/LeaseDetail', [
            'lease' => $lease, 'supplier' => Contact::where('company_id', $company->id)->whereKey($lease->supplier_id)->value('name'),
            'periods' => $lease->periods()->orderBy('due_on')->paginate(24, pageName: 'schedule_page')->withQueryString(),
            'accruals' => $lease->accruals()->latest('posting_on')->paginate(12, pageName: 'accrual_page')->withQueryString(),
            'payments' => $lease->payments()->where('status', '<>', 'pending')->latest('id')->paginate(12, pageName: 'payment_page')->withQueryString(),
            'pendingPayment' => $pending,
            'openingCosts' => $lease->initialCosts()->orderBy('id')->get(),
            'remaining' => $remaining,
            'canReview' => $lease->status === 'pending' && $lease->prepared_by && $lease->prepared_by !== $actor->id && $actor->hasPermission($company->id, 'assets.post'),
            'canAccrue' => $lease->status === 'active' && $actor->hasPermission($company->id, 'assets.post'),
            'canReviewPayment' => $pending && $pending->prepared_by && $pending->prepared_by !== $actor->id && $actor->hasPermission($company->id, 'payments.post'),
            'canPreparePayment' => $canPreparePayment,
            'cashAccounts' => $canPreparePayment ? Account::where('company_id', $company->id)->where('type', 'asset')->where('active', true)
                ->where('normal_balance', 'debit')->whereIn('subtype', ['cash', 'bank'])
                ->whereNotIn('id', DB::table('bank_accounts')->where('company_id', $company->id)->whereNotNull('ledger_account_id')
                    ->where(fn ($q) => $q->where('currency', '<>', $company->base_currency)->orWhere('active', false))->select('ledger_account_id'))
                ->orderBy('code')->get(['id', 'name', 'code']) : [],
        ]);
    }

    public function store(Request $request, CompanyContext $context, LeaseAccounting $service)
    {
        $lease = $service->prepare($context->current($request), $request->user(), $request->all());

        return redirect('/assets/leases/'.$lease->id)->with('success', 'Lease submitted for Finance review.');
    }

    public function review(Request $request, CompanyContext $context, CompanyLease $lease, LeaseAccounting $service)
    {
        $service->review($context->current($request), $lease, $request->user(), $request->all());

        return back()->with('success', 'Lease review recorded.');
    }

    public function accrue(Request $request, CompanyContext $context, CompanyLease $lease, LeaseAccounting $service)
    {
        $posted = $service->accrue($context->current($request), $lease, $request->user(), $request->all());

        return back()->with('success', $posted ? 'Lease accrual posted.' : 'Lease accrual is already current on that date.');
    }

    public function preparePayment(Request $request, CompanyContext $context, CompanyLease $lease, LeasePayments $service)
    {
        $service->prepare($context->current($request), $lease, $request->user(), $request->all());

        return back()->with('success', 'Recorded lease payment submitted for review.');
    }

    public function reviewPayment(Request $request, CompanyContext $context, CompanyLease $lease, LeasePayment $payment, LeasePayments $service)
    {
        $service->review($context->current($request), $lease, $payment, $request->user(), $request->all());

        return back()->with('success', 'Lease payment review recorded.');
    }
}

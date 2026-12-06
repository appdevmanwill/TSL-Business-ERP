<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\SoftwareAssetAction;
use App\Models\SoftwareIntangible;
use App\Services\CompanyContext;
use App\Services\SoftwareAssetLifecycle;
use App\Services\SoftwareAssetSchedule;
use App\Services\SoftwareIntangibles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SoftwareIntangibleController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $canPrepare = $actor->hasPermission($company->id, 'accounting.view') && $actor->hasPermission($company->id, 'assets.manage');
        $accounts = $canPrepare ? Account::where('company_id', $company->id)->where('active', true)
            ->whereIn('subtype', array_column(SoftwareIntangibles::ACCOUNT_ROLES, 0))->orderBy('code')
            ->get(['id', 'name', 'code', 'type', 'normal_balance', 'subtype']) : [];
        $filter = $request->validate(['source' => 'nullable|string|max:60']);
        $candidates = [];
        if ($canPrepare) {
            $query = DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('a.company_id', $company->id)->where('j.company_id', $company->id)
                ->where('a.active', true)->whereIn('a.subtype', ['software_asset', 'software_wip'])
                ->where('j.status', 'posted')->where('j.source_type', 'manual_journal')->where('l.debit_minor', '>', 0)->where('l.credit_minor', 0)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('software_intangible_costs as c')->whereColumn('c.claimed_line_id', 'l.id'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as r')->where('r.status', 'posted')->whereColumn('r.reverses_entry_id', 'j.id'));
            if (($filter['source'] ?? '') !== '') {
                $term = '%'.str_replace(['!', '_', '%'], ['!!', '!_', '!%'], $filter['source']).'%';
                $query->where(fn ($match) => $match->whereRaw("j.entry_no LIKE ? ESCAPE '!'", [$term])->orWhereRaw("j.description LIKE ? ESCAPE '!'", [$term]));
            }
            $candidates = $query->orderByDesc('j.entry_date')->orderByDesc('l.id')->limit(100)
                ->get(['l.id', 'l.account_id', 'l.debit_minor', 'j.entry_no', 'j.entry_date', 'j.description']);
        }

        return Inertia::render('Assets/Software', [
            'assets' => SoftwareIntangible::where('company_id', $company->id)->latest('id')->paginate(20)->withQueryString(),
            'accounts' => $accounts, 'candidates' => $candidates, 'filter' => $filter, 'canPrepare' => $canPrepare,
            'accountRoles' => SoftwareIntangibles::ACCOUNT_ROLES, 'criteria' => SoftwareIntangibles::DEVELOPMENT_CRITERIA,
        ]);
    }

    public function show(Request $request, CompanyContext $context, SoftwareIntangible $asset)
    {
        $company = $context->current($request);
        abort_unless($asset->company_id === $company->id, 404);
        $actor = $request->user();
        $ledger = $actor->hasPermission($company->id, 'accounting.view');
        $canPost = $ledger && $actor->hasPermission($company->id, 'assets.post');
        $canManage = $ledger && $actor->hasPermission($company->id, 'assets.manage');
        $applied = $asset->lifecycleActions()->where('status', 'applied')->latest('id')->first();
        $pending = $asset->lifecycleActions()->where('status', 'pending')->first();
        $impairment = $asset->lifecycleActions()->where('status', 'applied')->where('kind', 'impairment')->oldest('id')->first();

        return Inertia::render('Assets/SoftwareDetail', [
            'asset' => $asset,
            'costs' => $ledger ? $asset->costs()->orderBy('id')->get() : [],
            'postings' => $asset->amortisations()->orderByDesc('posting_on')->paginate(25)->withQueryString(),
            'canReview' => $canPost && $asset->status === 'pending' && $asset->prepared_by && $asset->prepared_by !== $actor->id,
            'canAmortise' => $canPost && $asset->status === 'active',
            'canPrepareAction' => $canManage && $asset->status === 'active' && ! $pending,
            'canReviewAction' => $canPost && $pending && $pending->prepared_by && $pending->prepared_by !== $actor->id,
            'pendingAction' => $ledger ? $pending : null,
            'actionHistory' => $ledger ? $asset->lifecycleActions()->where('status', '<>', 'pending')
                ->latest('id')->paginate(15, pageName: 'actions_page')->withQueryString() : null,
            'scheduleEnd' => SoftwareAssetSchedule::endsOn($asset, $applied)->subDay()->toDateString(),
            'earliestActionOn' => ($applied?->effective_on ?? $asset->available_on)->toDateString(),
            'impairmentAccounts' => $canManage ? $impairment?->only(['impairment_account_id', 'impairment_expense_id']) : null,
            'actionAccounts' => $canManage && $asset->status === 'active' ? Account::where('company_id', $company->id)
                ->where('active', true)->where(fn ($query) => $query->whereIn('type', ['expense', 'other_income'])
                ->orWhereIn('subtype', ['cash', 'bank', 'software_accum_impairment']))
                ->orderBy('code')->get(['id', 'name', 'code', 'type', 'subtype', 'normal_balance']) : [],
        ]);
    }

    public function store(Request $request, CompanyContext $context, SoftwareIntangibles $service)
    {
        $asset = $service->prepare($context->current($request), $request->user(), $request->all());

        return redirect('/assets/software/'.$asset->id)->with('success', 'Software recognition submitted for review.');
    }

    public function review(Request $request, CompanyContext $context, SoftwareIntangible $asset, SoftwareIntangibles $service)
    {
        $service->review($context->current($request), $asset, $request->user(), $request->all());

        return back()->with('success', 'Software recognition reviewed.');
    }

    public function amortise(Request $request, CompanyContext $context, SoftwareIntangible $asset, SoftwareIntangibles $service)
    {
        $amount = $service->amortise($context->current($request), $asset, $request->user(), $request->all());

        return back()->with('success', $amount > 0 ? 'Amortisation posted.' : 'Amortisation is already up to date for that date.');
    }

    public function prepareAction(Request $request, CompanyContext $context, SoftwareIntangible $asset, SoftwareAssetLifecycle $service)
    {
        $service->prepare($context->current($request), $asset, $request->user(), $request->all());

        return back()->with('success', 'Software asset action submitted for review.');
    }

    public function reviewAction(Request $request, CompanyContext $context, SoftwareIntangible $asset, SoftwareAssetAction $action, SoftwareAssetLifecycle $service)
    {
        $service->review($context->current($request), $asset, $action, $request->user(), $request->all());

        return back()->with('success', 'Software asset action reviewed.');
    }
}

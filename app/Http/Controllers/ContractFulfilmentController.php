<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\ServiceContract;
use App\Services\CompanyContext;
use App\Services\ContractAccounting;
use App\Services\ContractFulfilment;
use App\Services\FinanceReviewSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class ContractFulfilmentController extends Controller
{
    public function show(Request $request, CompanyContext $context, ServiceContract $contract, ContractFulfilment $costs, ContractAccounting $accounting)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $today = $company->localNow()->toDateString();
        $filters = $request->validate(['as_of' => 'nullable|date_format:Y-m-d|before_or_equal:'.$today, 'search' => 'nullable|string|max:120']);
        $date = $filters['as_of'] ?? $today;
        $term = trim($filters['search'] ?? '');
        $actor = $request->user();
        $policy = $accounting->policy($company->id);
        $configured = ! empty($policy?->fulfilment_account_id);
        $canPrepare = $configured && $contract->status === 'active' && $accounting->canPrepare($company, $actor);
        $canReview = $accounting->canReview($company, $actor);
        $reviews = $costs->reviews($contract);
        $posted = (clone $reviews)->where('contract_fulfilment_reviews.status', 'posted')->where('posting_on', '<=', $date);
        $position = (clone $posted)->selectRaw("COALESCE(SUM(carrying_minor - before_minor), 0) AS carrying,
            COALESCE(SUM(CASE WHEN kind = 'capitalise' THEN carrying_minor ELSE 0 END), 0) AS cost,
            COALESCE(SUM(CASE WHEN kind = 'amortise' THEN before_minor - carrying_minor ELSE 0 END), 0) AS amortised,
            COALESCE(SUM(CASE WHEN kind IN ('recoverability', 'write_off') THEN before_minor - carrying_minor ELSE 0 END), 0) AS losses")->toBase()->first();
        $ledger = (clone $posted)->join('journal_entries as posted', 'posted.id', '=', 'contract_fulfilment_reviews.journal_entry_id')
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'posted.id')->where('posted.status', 'posted')
            ->where('posted.company_id', $company->id)->where('line.account_id', $policy?->fulfilment_account_id)
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS amount')->value('amount');
        $assets = (clone $reviews)->where('status', 'posted')->where('kind', 'capitalise')->latest('id')->paginate(12, pageName: 'asset_page')->withQueryString();
        $assetIds = $assets->getCollection()->modelKeys();
        $last = (clone $reviews)->whereIn('capitalisation_id', $assetIds)->where('status', 'posted')
            ->whereIn('id', (clone $reviews)->whereIn('capitalisation_id', $assetIds)->where('status', 'posted')->groupBy('capitalisation_id')->selectRaw('MAX(id)'))
            ->get()->keyBy('capitalisation_id');
        $pending = (clone $reviews)->whereIn('capitalisation_id', $assetIds)->where('status', 'pending')->pluck('capitalisation_id')->flip();

        return Inertia::render('Contracts/FulfilmentCosts', ['contract' => $contract->only(['id', 'reference', 'status', 'agreed_on']),
            'today' => $today, 'asOf' => $date, 'search' => $term, 'currency' => $company->base_currency, 'configured' => $configured,
            'canConfigure' => $policy && ! $configured && app(FinanceReviewSettings::class)->canManage($company, $actor),
            'canPrepare' => $canPrepare, 'kinds' => ContractFulfilment::KINDS,
            'obligations' => $contract->obligations()->get(['id', 'description', 'earned_bps', 'closed_on']),
            'candidates' => $canPrepare ? $costs->candidates($company, $contract, $today, $term) : [],
            'position' => array_map(SupportedMinor::amount(...), (array) $position) + ['ledger' => SupportedMinor::amount($ledger)],
            'assets' => $assets->through(function ($asset) use ($last, $pending, $canPrepare) {
                $current = $last->get($asset->id, $asset);

                return $asset->only(['id', 'reference', 'contract_obligation_id', 'input_minor']) + $current->only(['carrying_minor', 'transferred_bps', 'unimpaired_minor'])
                    + ['last_posting_on' => $current->posting_on->toDateString(), 'closed' => $current->kind === 'write_off',
                        'canChange' => $canPrepare && ! $pending->has($asset->id) && $current->transferred_bps < 10000 && $current->kind !== 'write_off'];
            }),
            'reviews' => $reviews->with('journal:id,entry_no')->latest('id')->paginate(15)->withQueryString()
                ->through(fn ($row) => $row->toArray() + ['canReview' => $canReview && $row->status === 'pending' && $row->prepared_by && $row->prepared_by !== $actor->id]),
        ]);
    }

    public function configure(Request $request, CompanyContext $context, ContractFulfilment $costs, ServiceContract $contract)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(['code' => 'required|regex:/^[A-Za-z0-9-]{2,24}$/D', 'reference' => 'required|string|min:8|max:160', 'confirmed' => 'accepted']);
        $costs->configure($company, $request->user(), $data['code'], $data['reference']);

        return back()->with('success', 'Dedicated contract fulfilment cost account configured.');
    }

    public function store(Request $request, CompanyContext $context, ContractFulfilment $costs, ServiceContract $contract)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(['kind' => 'required|in:'.implode(',', array_keys(ContractFulfilment::KINDS)), 'posting_on' => 'required|date_format:Y-m-d',
            'capitalisation_id' => 'exclude_if:kind,capitalise|required|integer|min:1',
            'obligation_id' => 'exclude_unless:kind,capitalise|required|integer|min:1', 'source_line_id' => 'exclude_unless:kind,capitalise|required|integer|min:1',
            'amount' => ['exclude_unless:kind,capitalise,recoverability', 'required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'transfer_percent' => ['exclude_unless:kind,amortise', 'required', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/D'],
            'reference' => 'required|string|min:3|max:160', 'basis' => 'required|string|min:15|max:1000', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $costs->prepare($company, $request->user(), $contract, $data);

        return back()->with('success', 'Contract cost submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, ContractFulfilment $costs, ServiceContract $contract, int $review)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted', 'note' => 'nullable|required_if:decision,decline|string|min:8|max:500']);
        $costs->review($company, $request->user(), $contract, $review, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Contract cost decision recorded.');
    }
}

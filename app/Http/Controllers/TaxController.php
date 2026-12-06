<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\CurrentTaxPosting;
use App\Models\CurrentTaxSettlement;
use App\Models\FixedAsset;
use App\Models\TaxReturn;
use App\Services\CompanyContext;
use App\Services\CurrentTaxPostings;
use App\Services\CurrentTaxSettlements;
use App\Services\StatutoryTaxService;
use App\Services\TaxService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TaxController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, TaxService $s)
    {
        $c = $ctx->current($r);

        return Inertia::render('Tax/Workspace', ['returns' => TaxReturn::where('company_id', $c->id)->latest('id')->paginate(20, ['id', 'type', 'period_start', 'period_end', 'amount_minor', 'status', 'policy_version']), 'policies' => app(StatutoryTaxService::class)->policies(), 'today' => $c->localNow()->toDateString(), 'assets' => FixedAsset::where('company_id', $c->id)->whereIn('status', ['active', 'archived'])->limit(200)->get(['id', 'name', 'cost_minor', 'acquired_on', 'policy_snapshot'])]);
    }

    public function calculate(Request $r, CompanyContext $ctx, StatutoryTaxService $service)
    {
        $saved = $service->save($ctx->current($r), $r->user(), $r->all());

        return redirect('/tax/calculations/'.$saved->id)->with('success', 'Versioned tax calculation saved for review. No journals or filing were created.');
    }

    public function download(Request $r, CompanyContext $ctx, TaxReturn $return)
    {
        abort_unless($return->company_id === $ctx->current($r)->id, 404);

        return response()->json($return->only(['id', 'type', 'period_start', 'period_end', 'status', 'amount_minor', 'policy_version', 'calculation']))->header('Content-Disposition', 'attachment; filename=tax-review-'.$return->id.'.json')->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $r, CompanyContext $ctx, TaxReturn $return, CurrentTaxPostings $currentTax, CurrentTaxSettlements $settlements)
    {
        $company = $ctx->current($r);
        abort_unless($return->company_id === $company->id, 404);
        $actor = $r->user();
        $author = $currentTax->author($return);
        $manage = $actor->hasPermission($company->id, 'tax.manage');
        $review = $manage && $actor->hasPermission($company->id, 'journals.post');
        $actions = CurrentTaxPosting::where('company_id', $company->id)->where('tax_return_id', $return->id)
            ->with('journal:id,entry_no')->latest('id')->get();
        $active = $actions->filter(fn ($action) => ! $action->corrects_id && in_array($action->status, ['pending', 'posted'], true)
            && ! $actions->contains(fn ($correction) => $correction->corrects_id === $action->id && $correction->status === 'posted'));
        $today = $company->localNow()->toDateString();
        $provisions = $active->filter(fn ($action) => $action->journal_entry_id && $action->status === 'posted');
        $history = $settlements->query($company->id)->whereIn('current_tax_posting_id', $actions->modelKeys())
            ->with(['journal:id,entry_no', 'original:id,prepared_by'])
            ->withExists(['corrections as has_correction' => fn ($query) => $query->whereIn('status', ['pending', 'posted'])])
            ->latest('id')->paginate(15, pageName: 'settlements_page')->withQueryString()
            ->through(fn (CurrentTaxSettlement $entry) => $entry->only([
                'id', 'corrects_id', 'current_tax_posting_id', 'kind', 'status', 'authority', 'reference', 'withholding_entry_id',
                'functional_currency', 'source_currency', 'exchange_rate', 'source_minor', 'source_base_minor', 'offset_account_id',
                'cit_minor', 'levy_minor', 'top_up_minor', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor', 'review_reference',
            ]) + [
                'settled_on' => $entry->settled_on->toDateString(), 'journal_number' => $entry->journal?->entry_no,
                'booked_source_base_minor' => abs(array_sum(array_map(
                    fn ($line) => $line[0] === (int) $entry->offset_account_id ? $line[1] - $line[2] : 0,
                    $entry->review_basis['projected']
                ))),
                'can_review' => $review && $entry->status === 'pending'
                    && ! in_array($actor->id, [$entry->prepared_by, $entry->original?->prepared_by], true),
                'can_correct' => $manage && $entry->status === 'posted' && ! $entry->corrects_id && ! $entry->has_correction
                    && $provisions->contains('id', $entry->current_tax_posting_id),
            ]);

        return Inertia::render('Tax/Calculation', ['record' => array_replace($return->toArray(), [
            'period_start' => $return->period_start->toDateString(), 'period_end' => $return->period_end->toDateString(),
        ]), 'taxSettlements' => [
            'today' => $today, 'currency' => $company->base_currency,
            'banks' => $manage ? Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')
                ->whereIn('subtype', ['cash', 'bank'])->orderBy('code')->get(['id', 'code', 'name']) : [],
            'provisions' => $provisions->values()->map(fn ($posting) => [
                'id' => $posting->id, 'posting_on' => $posting->posting_on->toDateString(), 'journal_number' => $posting->journal?->entry_no,
                'remaining' => $settlements->balance($posting),
                'can_prepare' => $manage && ! $actions->contains(fn ($action) => $action->corrects_id === $posting->id && $action->status === 'pending'),
            ]),
            'history' => $history,
        ], 'currentTax' => [
            'today' => $today, 'currency' => $company->base_currency,
            'can_prepare' => $manage && $author && $return->type === 'CIT / development levy' && isset($return->calculation['inputs'])
                && $return->period_end->toDateString() <= $today && $active->isEmpty(),
            'accounts' => $manage ? $currentTax->accounts($company)->orderBy('code')->get(['id', 'code', 'name', 'subtype']) : [],
            'actions' => $actions->map(fn (CurrentTaxPosting $action) => $action->only([
                'id', 'corrects_id', 'status', 'currency', 'exchange_rate', 'expense_account_id', 'cit_account_id', 'levy_account_id',
                'top_up_account_id', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor', 'reference', 'review_reference',
            ]) + [
                'posting_on' => $action->posting_on->toDateString(), 'journal_number' => $action->journal?->entry_no,
                'can_review' => $review && $author && $action->prepared_by && $action->status === 'pending'
                    && ! in_array($actor->id, [$author, $action->prepared_by, $actions->find($action->corrects_id)?->prepared_by], true),
                'can_correct' => $manage && $action->status === 'posted' && $active->contains('id', $action->id)
                    && ! $actions->contains(fn ($a) => $a->corrects_id === $action->id && $a->status === 'pending'),
            ]),
        ]]);
    }
}

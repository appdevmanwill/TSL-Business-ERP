<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Company;
use App\Models\DeferredTaxReview;
use App\Services\CompanyContext;
use App\Services\DeferredTaxReviews;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class DeferredTaxController extends Controller
{
    public function index(Request $request, CompanyContext $context, DeferredTaxReviews $service)
    {
        return $this->page($request, $context->current($request), $service);
    }

    public function show(Request $request, CompanyContext $context, DeferredTaxReviews $service, DeferredTaxReview $review)
    {
        $company = $context->current($request);
        abort_unless($review->company_id === $company->id, 404);

        return $this->page($request, $company, $service, $review);
    }

    public function prepare(Request $request, CompanyContext $context, DeferredTaxReviews $service)
    {
        $unsigned = 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D';
        $data = $request->validate([
            'reported_on' => 'required|date_format:Y-m-d', 'reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted',
            'asset_account_id' => 'nullable|integer|min:1', 'liability_account_id' => 'nullable|integer|min:1',
            'expense_account_id' => 'nullable|integer|min:1', 'oci_account_id' => 'nullable|integer|min:1', 'equity_account_id' => 'nullable|integer|min:1',
            'items' => 'required|array|min:1|max:100',
            'items.*' => 'required|array:code,description,authority,kind,attribution,source_account_id,source_offset_account_id,carrying_amount,tax_basis,rate_percent,recognized_amount,basis_reference,recognition_reference,exception',
            'items.*.code' => ['required', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}$/D'],
            'items.*.description' => 'required|string|max:160', 'items.*.authority' => 'required|string|min:2|max:100',
            'items.*.kind' => 'required|in:asset,liability,loss,credit', 'items.*.attribution' => 'required|in:expense,oci,equity',
            'items.*.source_account_id' => 'nullable|integer|min:1', 'items.*.source_offset_account_id' => 'nullable|integer|min:1',
            'items.*.carrying_amount' => ['nullable', $unsigned],
            'items.*.tax_basis' => ['required', 'regex:/^-?\d{1,14}(?:\.\d{1,2})?$/D'],
            'items.*.rate_percent' => ['nullable', 'regex:/^\d{1,3}(?:\.\d{1,6})?$/D'],
            'items.*.recognized_amount' => ['nullable', $unsigned],
            'items.*.basis_reference' => 'required|string|min:8|max:500',
            'items.*.recognition_reference' => 'nullable|string|min:8|max:500', 'items.*.exception' => 'required|boolean',
        ]);
        $review = $service->prepare($context->current($request), $request->user(), $data);

        return redirect('/tax/deferred/'.$review->id)->with('success', 'Deferred tax schedule submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, DeferredTaxReviews $service, DeferredTaxReview $review)
    {
        $data = $request->validate(['decision' => 'required|in:approve,decline',
            'review_reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->review($context->current($request), $request->user(), $review, $data);

        return redirect('/tax/deferred/'.$review->id)->with('success', 'Deferred tax review recorded.');
    }

    public function download(Request $request, CompanyContext $context, DeferredTaxReview $review)
    {
        abort_unless($review->company_id === $context->current($request)->id, 404);

        return response()->json($this->detail($review))->header('Cache-Control', 'private, no-store')
            ->header('Content-Disposition', 'attachment; filename="deferred-tax-'.$review->id.'.json"');
    }

    private function page(Request $request, Company $company, DeferredTaxReviews $service, ?DeferredTaxReview $selected = null)
    {
        $actor = $request->user();
        $manage = $actor->hasPermission($company->id, 'tax.manage');
        $latest = $service->latest($company->id);
        $hasPending = $service->query($company->id)->where('status', 'pending')->exists();
        $canPrepare = $manage && ! $hasPending;
        $records = $service->query($company->id)->latest('id')->paginate(15)->withQueryString()->through(fn (DeferredTaxReview $review) => [
            'id' => $review->id, 'reported_on' => $review->reported_on->toDateString(), 'status' => $review->status,
        ]);

        return Inertia::render('Tax/DeferredTax', [
            'currency' => $company->base_currency, 'today' => $company->localNow()->toDateString(),
            'canPrepare' => $canPrepare, 'pending' => $hasPending,
            'canReview' => $selected && $selected->status === 'pending' && $selected->prepared_by !== $actor->id
                && $manage && $actor->hasPermission($company->id, 'journals.post'),
            'selected' => $selected ? $this->detail($selected) : null, 'records' => $records,
            'prior' => $latest && $canPrepare ? $this->detail($latest) : null,
            'accounts' => Account::where('company_id', $company->id)->where(function ($query) use ($canPrepare) {
                $query->whereIn('subtype', DeferredTaxReviews::ACCOUNTS);
                if ($canPrepare) {
                    $query->orWhereIn('type', ['asset', 'liability']);
                }
            })->orderBy('code')->get(['id', 'code', 'name', 'type', 'subtype', 'active']),
        ]);
    }

    private function detail(DeferredTaxReview $review): array
    {
        return $review->only(['id', 'status', 'currency', 'reference', 'review_reference', 'asset_account_id', 'liability_account_id',
            'expense_account_id', 'oci_account_id', 'equity_account_id', 'prior_review_id']) + [
                'reported_on' => $review->reported_on->toDateString(), 'items' => $review->items()->orderBy('id')->get(),
                'journal_number' => $review->journal?->entry_no, 'basis' => $review->review_basis,
            ];
    }
}

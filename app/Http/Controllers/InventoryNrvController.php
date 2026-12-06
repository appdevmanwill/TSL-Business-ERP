<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryNrvReview;
use App\Models\Product;
use App\Services\CompanyContext;
use App\Services\InventoryCostLedger;
use App\Services\InventoryNrvReviews;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class InventoryNrvController extends Controller
{
    public function index(Request $request, CompanyContext $context, InventoryNrvReviews $service)
    {
        $company = $context->current($request);
        $input = $request->validate(['product' => 'nullable|integer|min:1']);
        $product = isset($input['product']) ? Product::where('company_id', $company->id)->where('track_stock', true)->findOrFail($input['product']) : null;

        return $this->page($request, $company, $service, product: $product);
    }

    public function show(Request $request, CompanyContext $context, InventoryNrvReviews $service, InventoryNrvReview $nrv)
    {
        $company = $context->current($request);
        abort_unless($nrv->company_id === $company->id, 404);

        return $this->page($request, $company, $service, $nrv);
    }

    public function prepare(Request $request, CompanyContext $context, InventoryNrvReviews $service)
    {
        $company = $context->current($request);
        $money = ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'];
        $input = $request->validate(['sku' => 'required|string|max:80', 'assessed_on' => 'required|date_format:Y-m-d',
            'serial_number' => 'nullable|string|max:120',
            'selling_price' => $money, 'completion_cost' => $money, 'selling_cost' => $money,
            'reference' => 'required|string|min:8|max:240', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $product = Product::where('company_id', $company->id)->where('track_stock', true)->where('sku', $input['sku'])->firstOrFail();
        $review = $service->prepare($company, $request->user(), $product, $input);

        return redirect('/inventory/accounting/nrv/'.$review->id)->with('success', 'Inventory valuation submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, InventoryNrvReviews $service, InventoryNrvReview $nrv)
    {
        $company = $context->current($request);
        abort_unless($nrv->company_id === $company->id, 404);
        $input = $request->validate(['decision' => 'required|in:approve,decline', 'review_reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->review($company, $request->user(), $nrv, $input);

        return redirect('/inventory/accounting/nrv/'.$nrv->id)->with('success', 'Inventory valuation decision recorded.');
    }

    private function page(Request $request, Company $company, InventoryNrvReviews $service, ?InventoryNrvReview $selected = null, ?Product $product = null)
    {
        $actor = $request->user();
        $policy = InventoryAccountingPolicy::forCompany($company->id);
        $summary = fn (InventoryNrvReview $row) => $row->only(['id', 'status', 'write_down_minor', 'reversal_minor', 'product', 'serial_number'])
            + ['assessed_on' => $row->assessed_on->toDateString()];
        $history = InventoryNrvReview::where('company_id', $company->id)->with('product:id,sku,name')->latest('id')->paginate(20)->through($summary);

        return Inertia::render('Inventory/NetRealisableValue', [
            'history' => $history, 'currency' => $company->base_currency, 'today' => $company->localNow()->toDateString(), 'start' => $policy?->effective_on,
            'product' => $product?->only(['id', 'sku', 'name', 'specific_costing']), 'canPrepare' => $policy && ! $selected && $service->canPrepare($company, $actor),
            'canReview' => $selected && $selected->status === 'pending' && $selected->prepared_by !== $actor->id && $service->canReview($company, $actor),
            'selected' => $selected ? $summary($selected->load('product:id,sku,name'))
                + $selected->only([...InventoryNrvReview::AMOUNTS, 'reference', 'review_reference'])
                + ['journal_id' => $selected->inventory_valuation_id ? app(InventoryCostLedger::class)->entries($company->id)
                    ->where('id', $selected->inventory_valuation_id)->value('journal_entry_id') : null] : null,
        ]);
    }
}

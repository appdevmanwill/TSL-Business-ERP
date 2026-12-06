<?php

namespace App\Http\Controllers;

use App\Models\CurrentTaxPosting;
use App\Models\CurrentTaxSettlement;
use App\Services\CompanyContext;
use App\Services\CurrentTaxSettlements;
use Illuminate\Http\Request;

final class CurrentTaxSettlementController extends Controller
{
    public function prepare(Request $request, CurrentTaxPosting $posting, CompanyContext $context, CurrentTaxSettlements $service)
    {
        $money = 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D';
        $data = $request->validate([
            'kind' => 'required|in:credit,cash', 'settled_on' => 'required|date_format:Y-m-d',
            'authority' => 'required|string|min:2|max:100', 'reference' => 'required|string|min:3|max:160',
            'source_currency' => ['required', 'regex:/^[A-Z]{3}$/D'], 'source_amount' => ['required', $money],
            'cit_amount' => ['nullable', $money], 'levy_amount' => ['nullable', $money], 'top_up_amount' => ['nullable', $money],
            'withholding_entry_id' => 'required_if:kind,credit|nullable|integer|min:1',
            'cash_account_id' => 'required_if:kind,cash|nullable|integer|min:1',
            'exchange_rate' => ['required_if:kind,cash', 'nullable', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'confirmed' => 'accepted',
        ]);
        $service->prepare($context->current($request), $request->user(), $posting, $data);

        return redirect('/tax/calculations/'.$posting->tax_return_id)->with('success', 'Tax settlement submitted for independent review.');
    }

    public function correct(Request $request, CurrentTaxSettlement $settlement, CompanyContext $context, CurrentTaxSettlements $service)
    {
        $data = $request->validate(['settled_on' => 'required|date_format:Y-m-d', 'reference' => 'required|string|min:8|max:160', 'confirmed' => 'accepted']);
        $service->correct($context->current($request), $request->user(), $settlement, $data);

        return redirect('/tax/calculations/'.$settlement->provision->tax_return_id)->with('success', 'Tax settlement correction submitted for independent review.');
    }

    public function review(Request $request, CurrentTaxSettlement $settlement, CompanyContext $context, CurrentTaxSettlements $service)
    {
        $data = $request->validate(['decision' => 'required|in:approve,decline',
            'review_reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->review($context->current($request), $request->user(), $settlement, $data);

        return redirect('/tax/calculations/'.$settlement->provision->tax_return_id)->with('success', 'Tax settlement decision recorded.');
    }
}

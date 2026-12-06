<?php

namespace App\Http\Controllers;

use App\Models\CurrentTaxPosting;
use App\Models\TaxReturn;
use App\Services\CompanyContext;
use App\Services\CurrentTaxPostings;
use Illuminate\Http\Request;

final class CurrentTaxPostingController extends Controller
{
    public function prepare(Request $request, TaxReturn $return, CompanyContext $context, CurrentTaxPostings $service)
    {
        $data = $request->validate([
            'posting_on' => 'required|date_format:Y-m-d', 'reference' => 'required|string|min:8|max:500',
            'exchange_rate' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'expense_account_id' => 'nullable|integer|min:1', 'cit_account_id' => 'nullable|integer|min:1',
            'levy_account_id' => 'nullable|integer|min:1', 'top_up_account_id' => 'nullable|integer|min:1',
            'confirmed' => 'accepted',
        ]);
        $service->prepare($context->current($request), $request->user(), $return, $data);

        return redirect('/tax/calculations/'.$return->id)->with('success', 'Current tax provision submitted for independent review.');
    }

    public function correct(Request $request, CurrentTaxPosting $posting, CompanyContext $context, CurrentTaxPostings $service)
    {
        $data = $request->validate([
            'posting_on' => 'required|date_format:Y-m-d', 'reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted',
        ]);
        $service->prepareCorrection($context->current($request), $request->user(), $posting, $data);

        return redirect('/tax/calculations/'.$posting->tax_return_id)->with('success', 'Current tax correction submitted for independent review.');
    }

    public function review(Request $request, CurrentTaxPosting $posting, CompanyContext $context, CurrentTaxPostings $service)
    {
        $data = $request->validate([
            'decision' => 'required|in:approve,decline', 'review_reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted',
        ]);
        $service->review($context->current($request), $request->user(), $posting, $data);

        return redirect('/tax/calculations/'.$posting->tax_return_id)->with('success', 'Current tax decision recorded.');
    }
}

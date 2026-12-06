<?php

namespace App\Http\Controllers;

use App\Models\VatRemittanceReview;
use App\Services\CompanyContext;
use App\Services\MonthlyTaxSchedule;
use App\Services\VatRemittanceReviews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class MonthlyTaxScheduleController extends Controller
{
    public function show(Request $request, CompanyContext $context, MonthlyTaxSchedule $service)
    {
        $company = $context->current($request);
        $dates = $service->dates($company, $this->filters($request));
        $actor = $request->user();
        $manage = $actor->hasPermission($company->id, 'tax.manage');
        $review = $manage && $actor->hasPermission($company->id, 'journals.post');

        return DB::transaction(function () use ($company, $dates, $actor, $manage, $review, $service) {
            $evidence = VatRemittanceReview::where('company_id', $company->id)->where('period_start', $dates['start'])
                ->with('journal:id,entry_no,created_by,posted_by')->select('vat_remittance_reviews.*')
                ->selectSub(DB::table('journal_entries as reversal')->whereColumn('reversal.reverses_entry_id', 'vat_remittance_reviews.journal_entry_id')
                    ->where('reversal.company_id', $company->id)->where('reversal.status', 'posted')
                    ->orderBy('reversal.entry_date')->limit(1)->select('reversal.entry_date'), 'reversed_on')
                ->latest('id')->paginate(20)->withQueryString()->through(function (VatRemittanceReview $record) use ($actor, $review) {
                    $canReview = $review && $record->status === 'pending' && $record->prepared_by
                        && ! in_array($actor->id, [$record->prepared_by, $record->journal->created_by, $record->journal->posted_by], true);

                    return $record->only(['id', 'status', 'authority', 'receipt_reference', 'amount_minor', 'currency',
                        'review_reference', 'reversed_on']) + [
                            'paid_on' => $record->paid_on->toDateString(),
                            'journal_number' => $record->journal->entry_no,
                            'can_review' => $canReview,
                        ];
                });

            return Inertia::render('Tax/MonthlySchedule', ['schedule' => $service->build($company, $dates), 'evidence' => $evidence, 'canPrepare' => $manage]);
        });
    }

    public function download(Request $request, CompanyContext $context, MonthlyTaxSchedule $service)
    {
        $company = $context->current($request);
        $dates = $service->dates($company, $this->filters($request));

        return response()->json(DB::transaction(fn () => $service->build($company, $dates)))
            ->header('Content-Disposition', 'attachment; filename="tax-schedule-'.$dates['month'].'.json"')->header('Cache-Control', 'private, no-store');
    }

    public function prepare(Request $request, CompanyContext $context, VatRemittanceReviews $service)
    {
        $data = $request->validate([
            'month' => 'required|date_format:Y-m', 'journal_number' => 'required|string|max:60',
            'authority' => 'required|string|min:2|max:100', 'receipt_reference' => 'required|string|min:3|max:160',
            'receipt_amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'], 'confirmed' => 'accepted',
        ]);
        $service->prepare($context->current($request), $request->user(), $data);

        return redirect('/tax/monthly?month='.$data['month'])->with('success', 'VAT payment evidence submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, VatRemittanceReview $review, VatRemittanceReviews $service)
    {
        $data = $request->validate(['decision' => 'required|in:confirm,decline', 'review_reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->review($context->current($request), $request->user(), $review, $data);

        return redirect('/tax/monthly?month='.$review->period_start->format('Y-m'))->with('success', 'VAT evidence review recorded.');
    }

    private function filters(Request $request): array
    {
        return $request->validate(['month' => 'nullable|date_format:Y-m', 'as_of' => 'nullable|date_format:Y-m-d']);
    }
}

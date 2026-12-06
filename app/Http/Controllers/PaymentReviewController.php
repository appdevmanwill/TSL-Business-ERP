<?php

namespace App\Http\Controllers;

use App\Models\PaymentReview;
use App\Services\CompanyContext;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class PaymentReviewController extends Controller
{
    public function index(Request $request, CompanyContext $context, PaymentService $payments)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $fullAccess = $actor->hasPermission($company->id, 'payments.view');
        abort_unless($fullAccess || $payments->canPrepare($actor, $company->id, invoice: true), 403);
        $data = $request->validate(['status' => 'nullable|in:pending,posted,declined,withdrawn,all']);
        $status = $data['status'] ?? 'pending';
        $canReview = $fullAccess && $payments->canReview($actor, $company->id);
        $canPreparePayment = $fullAccess && $payments->canPrepare($actor, $company->id);
        $canPrepareReceipt = $payments->canPrepare($actor, $company->id, invoice: true);
        $reviews = PaymentReview::where('company_id', $company->id)
            ->when(! $fullAccess, fn ($query) => $query->where('prepared_by', $actor->id)->whereNotNull('source_invoice_id'))
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->with(['preparer:id,name', 'reviewer:id,name', 'payment:id,payment_no'])->latest('id')->paginate(15)->withQueryString()
            ->through(function (PaymentReview $review) use ($actor, $canReview, $canPreparePayment, $canPrepareReceipt, $fullAccess) {
                $own = (int) $review->prepared_by === $actor->id;
                $pending = $review->status === 'pending';
                $snapshot = $review->snapshot;
                if (! $fullAccess) {
                    unset($snapshot['ledger']);
                }

                return [
                    'id' => $review->id, 'status' => $review->status, 'snapshot' => $snapshot,
                    'preparer' => $review->preparer?->name, 'reviewer' => $review->reviewer?->name,
                    'resolution_note' => $review->resolution_note, 'payment_no' => $review->payment?->payment_no,
                    'resolved_at' => $review->resolved_at?->toIso8601String(), 'revision' => $review->revision(),
                    'can_approve' => $pending && ! $own && $canReview,
                    'can_withdraw' => $pending && $own && ($review->source_invoice_id ? $canPrepareReceipt : $canPreparePayment),
                    'source_invoice_id' => $review->source_invoice_id,
                ];
            });

        return Inertia::render('Payments/Review', ['reviews' => $reviews, 'status' => $status, 'canViewPayments' => $fullAccess]);
    }

    public function approve(Request $request, CompanyContext $context, PaymentReview $review, PaymentService $payments)
    {
        abort_unless($review->company_id === $context->current($request)->id, 404);
        $data = $request->validate(['expected_revision' => 'required|string|size:64', 'confirmed' => 'required|accepted']);
        $payments->approve($review, $request->user(), $data['expected_revision']);

        return back()->with('success', 'Reviewed payment posted.');
    }

    public function decline(Request $request, CompanyContext $context, PaymentReview $review, PaymentService $payments)
    {
        abort_unless($review->company_id === $context->current($request)->id, 404);
        $data = $request->validate(['expected_revision' => 'required|string|size:64', 'reason' => 'required|string|min:8|max:500']);
        $payments->decline($review, $request->user(), $data['expected_revision'], $data['reason']);

        return back()->with('success', 'Payment review closed.');
    }
}

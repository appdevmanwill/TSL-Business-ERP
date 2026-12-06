<?php

namespace App\Http\Controllers;

use App\Models\AccountingActionRequest;
use App\Services\AccountingActionReview;
use App\Services\CloseService;
use App\Services\CompanyContext;
use App\Services\JournalService;
use App\Services\TransactionCorrectionService;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class AccountingActionReviewController extends Controller
{
    public function index(Request $request, CompanyContext $context, AccountingActionReview $review)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $actions = array_values(array_filter(array_keys(AccountingActionReview::GRANTS),
            fn (string $action) => $review->canRequest($actor, $company->id, $action)));
        abort_if($actions === [], 403);
        $data = $request->validate(['status' => 'nullable|in:pending,approved,declined,withdrawn,all']);
        $status = $data['status'] ?? 'pending';
        $approver = $actor->hasPermission($company->id, AccountingActionReview::APPROVE);

        $items = AccountingActionRequest::where('company_id', $company->id)->whereIn('action', $actions)
            ->when($status !== 'all', fn ($rows) => $rows->where('status', $status))
            ->with(['requester:id,name', 'reviewer:id,name'])->latest('id')->paginate(15)->withQueryString()
            ->through(function (AccountingActionRequest $item) use ($actor, $approver) {
                $own = (int) $item->requested_by === $actor->id;

                return [
                    'id' => $item->id, 'target_id' => $item->target_id, 'action' => $item->action, 'snapshot' => $item->snapshot,
                    'effective_date' => $item->effective_date?->toDateString(), 'reason' => $item->reason,
                    'status' => $item->status, 'requester' => $item->requester?->name,
                    'reviewer' => $item->reviewer?->name, 'resolved_at' => $item->resolved_at?->toIso8601String(),
                    'revision' => $item->revision(), 'resolution_note' => $item->resolution_note,
                    'can_approve' => $item->status === 'pending' && $approver && ! $own,
                    'can_withdraw' => $item->status === 'pending' && $own,
                ];
            });

        return Inertia::render('Accounting/ActionReview', ['reviews' => $items, 'status' => $status]);
    }

    public function approve(Request $request, CompanyContext $context, AccountingActionRequest $review, AccountingActionReview $service, JournalService $journals, TransactionCorrectionService $corrections, CloseService $close)
    {
        abort_unless($review->company_id === $context->current($request)->id, 404);
        $actor = $request->user();
        abort_unless($service->canApprove($review, $actor), 403);
        $data = $request->validate(['expected_revision' => 'required|string|size:64', 'confirmed' => 'required|accepted']);
        $target = $service->target($review);
        $date = $review->effective_date?->toDateString();
        $revision = $data['expected_revision'];
        match ($review->action) {
            AccountingActionRequest::JOURNAL_REVERSAL => $journals->reverse($target, $date, $review->reason, $actor->id, $review->id, $revision),
            AccountingActionRequest::TRANSACTION_REVERSAL => $corrections->reverse($target, $actor, $date, $review->reason, $review->id, $revision),
            AccountingActionRequest::PERIOD_REOPEN => $close->reopen($target, $actor->id, $review->id, $revision),
        };

        return back()->with('success', 'Approved accounting action applied.');
    }

    public function decline(Request $request, CompanyContext $context, AccountingActionRequest $review, AccountingActionReview $service)
    {
        abort_unless($review->company_id === $context->current($request)->id, 404);
        $data = $request->validate(['expected_revision' => 'required|string|size:64', 'reason' => 'required|string|min:8|max:500']);
        $service->decline($review, $request->user(), $data['expected_revision'], $data['reason']);

        return back()->with('success', 'Request closed.');
    }
}

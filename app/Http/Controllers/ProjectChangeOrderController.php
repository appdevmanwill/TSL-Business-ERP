<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectChangeOrder;
use App\Services\CompanyContext;
use App\Services\Money;
use App\Services\ProjectChangeOrders;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class ProjectChangeOrderController extends Controller
{
    public function index(Request $request, CompanyContext $context, Project $project, ProjectChangeOrders $changes)
    {
        $company = $context->current($request);
        abort_unless($project->company_id === $company->id, 404);
        $actor = $request->user();
        $terms = ProjectChangeOrders::snapshot($project);
        $canApply = in_array($project->status, ['active', 'on_hold'], true);
        $orders = $project->changeOrders()->with(['requester:id,name', 'reviewer:id,name', 'customer:id,name'])->latest('id')->paginate(10)
            ->through(fn (ProjectChangeOrder $order) => $order->toArray() + [
                'can_review' => $changes->canReview($company, $actor, $order),
                'can_approve' => $canApply && $changes->canApprove($company, $actor, $order),
                'requires_finance' => $order->changesBudget(),
            ]);

        return Inertia::render('Projects/ChangeOrders', ['project' => $project->only(['id', 'name', 'code']), 'orders' => $orders,
            'terms' => $terms, 'proposedBudget' => Money::toDecimal($terms['budget_minor']),
            'proposedContract' => Money::toDecimal($terms['contract_value_minor']), 'termsRevision' => $changes->revision($project, $terms),
            'canRequest' => $changes->canRequest($company, $project, $actor) && ! $project->changeOrders()->where('status', 'pending')->exists(),
            'today' => $company->localNow()->toDateString()]);
    }

    public function store(Request $request, CompanyContext $context, Project $project, ProjectChangeOrders $changes)
    {
        $company = $context->current($request);
        abort_unless($project->company_id === $company->id, 404);
        $data = $request->validate([
            'contract_value' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'budget' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'budget_exchange_rate' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'starts_on' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01', 'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01',
            'reference' => 'required|string|max:160', 'evidence_on' => 'required|date_format:Y-m-d|after_or_equal:1000-01-01',
            'scope_change' => 'required|string|min:8|max:4000', 'terms_revision' => 'required|size:64|alpha_num:ascii',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        if (isset($data['starts_on'], $data['ends_on']) && $data['ends_on'] < $data['starts_on']) {
            throw ValidationException::withMessages(['ends_on' => 'The target date must be on or after the start date.']);
        }
        $changes->request($company, $project, $request->user(), $data);

        return redirect('/projects/'.$project->id.'/changes')->with('success', 'Project change submitted for review.');
    }

    public function review(Request $request, CompanyContext $context, Project $project, ProjectChangeOrder $order, ProjectChangeOrders $changes)
    {
        $company = $context->current($request);
        abort_unless($project->company_id === $company->id && $order->project_id === $project->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted',
            'note' => 'nullable|required_if:decision,decline|string|min:8|max:500']);
        $changes->review($company, $project, $order, $request->user(), $data['decision'] === 'approve', $data['note'] ?? null);

        return redirect('/projects/'.$project->id.'/changes')->with('success', 'Project change decision recorded.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\InvoiceOccurrence;
use App\Models\InvoiceSchedule;
use App\Services\CompanyContext;
use App\Services\RecurringInvoiceService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;

final class RecurringInvoiceController extends Controller
{
    private const BASE_PATH = '/recurring-invoices';

    public function index(Request $request, CompanyContext $context, RecurringInvoiceService $billing)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $input = $request->validate(['q' => 'nullable|string|max:100', 'source' => 'nullable|integer|min:1']);
        $canPrepare = $billing->canPrepare($company, $actor);
        $sources = [];
        if ($canPrepare) {
            $sourceInvoices = BusinessDocument::where('company_id', $company->id)->where('type', 'invoice')
                ->whereIn('status', RecurringInvoiceService::SOURCE_STATES)->whereNotNull('contact_id')
                ->where(fn ($query) => $query->whereNull('metadata->recurring_invoice')->orWhere('metadata->recurring_invoice', false))
                ->whereNotIn('id', InvoiceSchedule::where('company_id', $company->id)->whereNotNull('claimed_source_id')->select('claimed_source_id'))
                ->with('contact:id,name,payment_terms_days');
            if (! empty($input['q'])) {
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $input['q']).'%';
                $sourceInvoices->whereRaw("number LIKE ? ESCAPE '!'", [$term]);
            }
            if (! empty($input['source'])) {
                $sourceInvoices->whereKey($input['source']);
            }
            $sources = $sourceInvoices->latest('issue_date')->latest('id')->limit(25)
                ->get(['id', 'contact_id', 'number', 'issue_date', 'currency', 'total_minor']);
        }
        $schedules = InvoiceSchedule::where('company_id', $company->id)->with('source:id,number')
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 WHEN status = 'active' THEN 1 WHEN status = 'paused' THEN 2 ELSE 3 END")
            ->orderBy('next_on')->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('RecurringInvoices/Index', ['schedules' => $schedules->through(fn (InvoiceSchedule $item) => Arr::only($item->toArray(), [
            'id', 'reference', 'status', 'starts_on', 'next_on', 'last_error', 'source',
        ])), 'canPrepare' => $canPrepare, 'sources' => $sources, 'query' => $input['q'] ?? '', 'selected' => $input['source'] ?? null,
            'today' => $company->localNow()->toDateString()]);
    }

    public function show(Request $request, CompanyContext $context, RecurringInvoiceService $billing, InvoiceSchedule $schedule)
    {
        $company = $context->current($request);
        abort_unless($schedule->company_id === $company->id, 404);
        $actor = $request->user();
        $source = $schedule->source()->with('contact:id,name')->firstOrFail();
        $today = $company->localNow()->toDateString();
        $due = $schedule->next_on && $schedule->next_on->toDateString() <= $today;
        $canReview = $schedule->prepared_by !== $actor->id && $billing->canReview($company, $actor);
        $history = $schedule->occurrences()->with('document:id,number,status')->latest('scheduled_on')->paginate(20)
            ->through(fn (InvoiceOccurrence $item) => Arr::only($item->toArray(), ['id', 'kind', 'scheduled_on', 'note', 'document']));

        return Inertia::render('RecurringInvoices/Show', ['schedule' => Arr::only($schedule->toArray(), ['id', 'reference', 'status', 'starts_on', 'ends_on',
            'next_on', 'interval_months', 'month_end', 'due_days', 'reviewed_at', 'review_note', 'last_error']),
            'source' => $source->only(['id', 'number', 'status', 'total_minor', 'currency', 'contact']),
            'sourceChanged' => ! in_array($source->status, RecurringInvoiceService::SOURCE_STATES, true)
                || ! hash_equals($schedule->source_digest, $billing->sourceDigest($source)),
            'history' => $history, 'today' => $today, 'canViewDocuments' => $actor->hasPermission($company->id, 'documents.view'),
            'canReview' => $canReview, 'canSkip' => $canReview && $due && in_array($schedule->status, ['paused', 'active'], true),
            'canGenerate' => $due && $schedule->status === 'active' && $schedule->prepared_by === $actor->id && $billing->canPrepare($company, $actor)]);
    }

    public function store(Request $request, CompanyContext $context, RecurringInvoiceService $billing)
    {
        $data = $request->validate(['source_document_id' => 'required|integer|min:1', 'reference' => 'required|string|min:3|max:100',
            'interval_months' => 'required|integer|in:1,3,12', 'month_end' => 'sometimes|boolean', 'due_days' => 'required|integer|min:0|max:365',
            'starts_on' => 'required|date_format:Y-m-d|before_or_equal:9998-12-31',
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on|before_or_equal:9998-12-31',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $schedule = $billing->prepare($context->current($request), $request->user(), $data);

        return redirect(self::BASE_PATH.'/'.$schedule->id)->with('success', 'Invoice schedule submitted for independent review.');
    }

    public function decide(Request $request, CompanyContext $context, RecurringInvoiceService $billing, InvoiceSchedule $schedule)
    {
        $company = $context->current($request);
        abort_unless($schedule->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline,pause,resume,end', 'confirmed' => 'accepted',
            'note' => 'nullable|required_unless:decision,approve|string|min:8|max:400']);
        $billing->decide($company, $schedule, $request->user(), $data['decision'], $data['note'] ?? null);

        return back()->with('success', 'Schedule decision recorded.');
    }

    public function generate(Request $request, CompanyContext $context, RecurringInvoiceService $billing, InvoiceSchedule $schedule)
    {
        $company = $context->current($request);
        abort_unless($schedule->company_id === $company->id, 404);
        $data = $request->validate(['scheduled_on' => 'required|date_format:Y-m-d', 'confirmed' => 'accepted']);
        $draft = $billing->generate($company, $schedule, $data['scheduled_on'], $request->user());
        if (! $draft) {
            throw new DomainException('This occurrence is no longer due. Refresh to see the current history.');
        }

        return redirect('/documents/view/'.$draft->id)->with('success', 'Recurring invoice draft generated.');
    }

    public function skip(Request $request, CompanyContext $context, RecurringInvoiceService $billing, InvoiceSchedule $schedule)
    {
        $company = $context->current($request);
        abort_unless($schedule->company_id === $company->id, 404);
        $data = $request->validate(['scheduled_on' => 'required|date_format:Y-m-d', 'confirmed' => 'accepted', 'note' => 'required|string|min:8|max:400']);
        $billing->skip($company, $schedule, $request->user(), $data['scheduled_on'], $data['note']);

        return back()->with('success', 'Scheduled occurrence skipped.');
    }
}

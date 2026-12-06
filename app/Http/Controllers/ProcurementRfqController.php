<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\ProcurementQuote;
use App\Models\ProcurementRfq;
use App\Models\Product;
use App\Models\Project;
use App\Models\TaxCode;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\FinancialDimensions;
use App\Services\Money;
use App\Services\ProcurementQuoteWorkflow;
use App\Services\ProcurementService;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class ProcurementRfqController extends Controller
{
    public function index(Request $request, CompanyContext $context, ProcurementService $procurement)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $canRequest = $actor->hasPermission($company->id, 'procurement.request');
        abort_unless($canRequest || $actor->hasPermission($company->id, 'procurement.approve'), 403);

        return Inertia::render('Procurement/RfqIndex', [
            'rfqs' => ProcurementRfq::where('company_id', $company->id)->withCount('quotes')->latest('id')->paginate(25),
            'canRequest' => $canRequest,
            'today' => $company->localNow()->toDateString(),
            'projects' => $canRequest ? Project::where('company_id', $company->id)->whereNotIn('status', ['cancelled', 'archived'])
                ->orderBy('name')->get(['id', 'code', 'name']) : [],
            'accounts' => $canRequest ? $procurement->detailAccounts($company->id)->orderBy('code')->get(['id', 'code', 'name']) : [],
            'products' => $canRequest ? Product::where('company_id', $company->id)->where('active', true)->orderBy('sku')->get(['id', 'sku', 'name']) : [],
            'dimensionOptions' => $canRequest ? app(FinancialDimensions::class)->options($company->id) : null,
        ]);
    }

    public function show(Request $request, CompanyContext $context, ProcurementRfq $rfq)
    {
        $company = $context->current($request);
        $actor = $request->user();
        abort_unless($rfq->company_id === $company->id, 404);
        abort_unless($rfq->canView($actor), 403);
        $today = $company->localNow()->toDateString();
        $canRequest = $actor->hasPermission($company->id, 'procurement.request');
        $canReview = $rfq->created_by && $rfq->created_by !== $actor->id && $actor->hasPermission($company->id, 'procurement.approve');
        $canRecord = $rfq->status === 'open' && $canRequest;
        $quotes = $rfq->quotes()->where('company_id', $company->id)->with(['supplier:id,name', 'lines', 'attachments:id,attachable_type,attachable_id,original_name,mime_type,size,sha256'])
            ->latest('id')->get();
        $latest = $quotes->groupBy(fn (ProcurementQuote $quote) => $quote->referenceKey())->map->first();

        return Inertia::render('Procurement/RfqShow', [
            'rfq' => array_intersect_key($rfq->attributesToArray(), array_flip([
                'id', 'number', 'purpose', 'status', 'requested_on', 'responses_due_on', 'selected_quote_id', 'selected_at', 'selection_reason',
            ])),
            'lines' => $rfq->lines->map(fn ($line) => $line->only(['id', 'description', 'uom']) + ['quantity' => Money::toDecimal($line->quantity_units, 4)]),
            'classification' => app(FinancialDimensions::class)->labels($rfq),
            'quotes' => $quotes->map(function (ProcurementQuote $quote) use ($today, $actor, $rfq, $canReview, $latest) {
                $expired = $quote->hasExpired($today);
                $superseded = $latest[$quote->referenceKey()]->id !== $quote->id;

                return $quote->attributesToArray() + [
                    'supplier' => $quote->supplier,
                    'lines' => $quote->lines,
                    'attachments' => $quote->attachments->map(fn ($file) => $file->only(['id', 'original_name', 'mime_type', 'size', 'sha256'])
                        + ['download_url' => '/attachments/'.$file->id.'/download']),
                    'expired' => $expired, 'superseded' => $superseded,
                    'canSelect' => $canReview && $rfq->status === 'open' && ! $expired && ! $superseded && $quote->created_by && $quote->created_by !== $actor->id,
                    'canAttach' => $rfq->status === 'open' && $quote->canAttachEvidence($actor),
                ];
            }),
            'today' => $today, 'canRecord' => $canRecord,
            'canReopen' => $rfq->status === 'selected' && $canReview,
            'canSubmit' => $canRequest && $rfq->status === 'selected' && $rfq->created_by === $actor->id && ! $rfq->selectedQuote?->hasExpired($today),
            'requisition' => $rfq->status === 'requisition' ? $rfq->selectedQuote?->requisition()->where('company_id', $company->id)->first(['id', 'number']) : null,
            'suppliers' => $canRecord ? Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])->orderBy('name')->get(['id', 'name']) : [],
            'taxCodes' => $canRecord ? TaxCode::where('company_id', $company->id)->where('active', true)->whereIn('usage', ['both', 'purchase'])
                ->orderBy('code')->get(['id', 'code', 'name', 'rate']) : [],
            'currencies' => app(DocumentSettingsService::class)->enabledCurrencies($company->id),
        ]);
    }

    public function scope(Request $request, CompanyContext $context, ProcurementRfq $rfq)
    {
        $company = $context->current($request);
        abort_unless($rfq->company_id === $company->id, 404);
        abort_unless($rfq->canView($request->user()), 403);

        return response()->view('procurement.rfq-scope', ['company' => $company, 'rfq' => $rfq])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, CompanyContext $context, ProcurementQuoteWorkflow $workflow)
    {
        $data = $request->validate([
            'purpose' => 'required|string|max:500', 'project_id' => 'nullable|integer', 'responses_due_on' => 'nullable|date_format:Y-m-d',
            'lines' => 'required|array|min:1|max:100', 'lines.*.description' => 'required|string|max:400', 'lines.*.uom' => 'nullable|string|max:24',
            'lines.*.quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/D'],
            'lines.*.product_id' => 'nullable|integer', 'lines.*.account_id' => 'required|integer', 'idempotency_key' => 'required|uuid',
        ] + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1'));
        $rfq = $workflow->open($context->current($request), $request->user(), $data);

        return redirect('/procurement/rfqs/'.$rfq->id)->with('success', 'Request for quotation opened.');
    }

    public function record(Request $request, CompanyContext $context, ProcurementQuoteWorkflow $workflow, ProcurementRfq $rfq)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer', 'reference' => 'required|string|max:160',
            'quoted_on' => 'required|date_format:Y-m-d', 'valid_until' => 'nullable|date_format:Y-m-d', 'delivery_on' => 'nullable|date_format:Y-m-d',
            'currency' => 'required|string|size:3', 'exchange_rate' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'terms' => 'nullable|string|max:1000', 'lines' => 'required|array|min:1|max:100', 'lines.*.line_id' => 'required|integer|distinct',
            'lines.*.tax_code_id' => 'nullable|integer', 'lines.*.unit_price' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'idempotency_key' => 'required|uuid',
        ]);
        $workflow->recordQuote($context->current($request), $request->user(), $rfq, $data);

        return back()->with('success', 'Supplier quotation recorded.');
    }

    public function select(Request $request, CompanyContext $context, ProcurementQuoteWorkflow $workflow, ProcurementRfq $rfq)
    {
        $data = $request->validate(['quote_id' => 'required|integer', 'reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $workflow->select($context->current($request), $request->user(), $rfq, $data['quote_id'], $data['reason']);

        return back()->with('success', 'Supplier quotation selected.');
    }

    public function reopen(Request $request, CompanyContext $context, ProcurementQuoteWorkflow $workflow, ProcurementRfq $rfq)
    {
        $data = $request->validate(['reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $workflow->reopen($context->current($request), $request->user(), $rfq, $data['reason']);

        return back()->with('success', 'Request for quotation reopened.');
    }

    public function requisition(Request $request, CompanyContext $context, ProcurementQuoteWorkflow $workflow, ProcurementRfq $rfq)
    {
        $request->validate(['confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $requisition = $workflow->requisition($context->current($request), $request->user(), $rfq);

        return redirect('/procurement/requests/'.$requisition->id)->with('success', 'Purchase requisition submitted for independent approval.');
    }
}

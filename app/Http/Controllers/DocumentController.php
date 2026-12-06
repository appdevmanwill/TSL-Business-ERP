<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Contact;
use App\Models\DocumentRevision;
use App\Models\DocumentTemplate;
use App\Models\Product;
use App\Models\Project;
use App\Models\ServiceContract;
use App\Models\Signatory;
use App\Models\TaxCode;
use App\Services\AnnualBudgetControl;
use App\Services\CompanyContext;
use App\Services\DocumentApprovalPolicy;
use App\Services\DocumentLineVat;
use App\Services\DocumentPresentationService;
use App\Services\DocumentRecoveryService;
use App\Services\DocumentRevisionService;
use App\Services\DocumentService;
use App\Services\DocumentSettingsService;
use App\Services\DocumentStatusService;
use App\Services\FinancialDimensions;
use App\Services\Money;
use App\Services\PaymentService;
use App\Services\ProcurementBillMatcher;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function catalog(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $search = $request->validate(['q' => 'required|string|min:2|max:100', 'type' => 'required|in:'.implode(',', DocumentService::CATALOG_TYPES)]);
        $query = $search['q'];
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query).'%';
        $price = $search['type'] !== 'bill' ? 'sale_price_minor as price_minor'
            : ($request->user()->hasPermission($company->id, 'procurement.view') ? 'purchase_price_minor as price_minor' : null);
        $items = Product::where('company_id', $company->id)->where('active', true)
            ->where(fn ($match) => $match->whereRaw("sku LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("name LIKE ? ESCAPE '!'", [$pattern]))
            ->orderByRaw('CASE WHEN sku = ? THEN 0 ELSE 1 END', [$query])->orderBy('sku')->orderBy('id')->limit(20)
            ->get(array_filter(['id', 'sku', 'name', 'type', $price]));

        return response()->json(['items' => $items])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $r, CompanyContext $ctx, string $type)
    {
        $c = $ctx->current($r);

        return Inertia::render('Documents/Index', ['type' => $type, 'documents' => BusinessDocument::with('contact')->where('company_id', $c->id)->where('type', $type)->latest('issue_date')->paginate(30)]);
    }

    public function create(Request $r, CompanyContext $ctx, string $type)
    {
        $c = $ctx->current($r);
        $preselectedContract = $type === 'invoice' && $r->filled('service_contract_id')
            ? ServiceContract::where('company_id', $c->id)->where('status', 'active')->findOrFail($r->integer('service_contract_id')) : null;
        $preselectedContact = $r->filled('contact_id') ? Contact::where('company_id', $c->id)->whereIn('type', in_array($type, ['bill', 'purchase_credit']) ? ['supplier', 'both'] : ['customer', 'both'])->findOrFail($r->integer('contact_id')) : null;
        $preselectedProject = $r->filled('project_id') ? Project::where('company_id', $c->id)->whereNotIn('status', ['archived', 'cancelled'])->findOrFail($r->integer('project_id')) : null;
        $preselectedTemplate = $r->filled('template_id') ? DocumentTemplate::where('company_id', $c->id)->where('active', true)->findOrFail($r->integer('template_id')) : null;
        $accounts = Account::where('company_id', $c->id)->where('active', true)->orderBy('code')->get();
        $bound = $r->route('document');
        $dimensions = app(FinancialDimensions::class);
        $sources = collect();
        if (in_array($type, ['sales_credit', 'purchase_credit'], true)) {
            abort_unless($r->user()->hasPermission($c->id, 'documents.view'), 403);
            $sources = BusinessDocument::with(['contact', 'lines.taxCode'])->where('company_id', $c->id)
                ->where('type', $type === 'sales_credit' ? 'invoice' : 'bill')->where('status', 'posted')->where('balance_minor', '>', 0)->get();
            $credits = BusinessDocument::where('company_id', $c->id)->where('type', $type)->where('status', 'posted')
                ->whereIn('source_document_id', $sources->modelKeys())->get()->groupBy('source_document_id');
            $defaultAccount = $accounts->firstWhere('code', $type === 'sales_credit' ? '4000' : '6000');
            $matcher = app(ProcurementBillMatcher::class);
            $sources = $sources->map(function ($source) use ($credits, $accounts, $defaultAccount, $matcher) {
                $prior = $credits->get($source->id, collect());
                $sourceBuckets = $source->metadata['detail_subtotals'] ?? [];
                $remaining = [];
                foreach ($sourceBuckets as $accountId => $minor) {
                    $used = (int) $prior->sum(fn ($credit) => (int) ($credit->metadata['detail_subtotals'][$accountId] ?? 0));
                    $account = $accounts->firstWhere('id', (int) $accountId);
                    $remaining[] = ['account_id' => (int) $accountId, 'account_name' => $account?->name ?? 'Unavailable account',
                        'active' => (bool) $account, 'remaining_subtotal_minor' => max(0, (int) $minor - $used)];
                }
                $lineVat = DocumentLineVat::applies($source);
                $allocatedCredit = $matcher->usesAllocatedCredit($source);
                $basis = [];
                if ($allocatedCredit) {
                    try {
                        $basis = $matcher->ordinaryCreditBasis($source);
                    } catch (\DomainException) {
                        // A historical bill missing its posting basis can still be viewed.
                    }
                }
                $exactLines = $lineVat || $allocatedCredit;
                $used = $exactLines ? app(DocumentLineVat::class)->credited($source) : [];
                $source->setAttribute('credit_context', ['provenance_available' => $allocatedCredit ? $basis !== []
                    : is_array($source->metadata['base_details'] ?? null) && $remaining !== [],
                    'requires_source_lines' => $exactLines,
                    'allocated_purchase' => $allocatedCredit,
                    'remaining_accounts' => $remaining, 'remaining_tax_minor' => max(0, (int) $source->tax_minor - (int) $prior->sum('tax_minor'))]);
                $source->setRelation('lines', $source->lines->map(function ($line) use ($defaultAccount, $allocatedCredit, $basis, $exactLines, $used) {
                    $line->setAttribute('resolved_account_id', $line->account_id ?? $defaultAccount?->id);
                    if ($exactLines) {
                        $original = $basis[$line->id] ?? null;
                        $eligible = $allocatedCredit ? $original && ! $original['requires_stock_return'] : isset($line->metadata['vat_posting']);
                        $line->setAttribute('remaining_subtotal_minor', $eligible ? max(0, $line->subtotal_minor - ($used[$line->id] ?? 0)) : 0);
                        $line->setAttribute('recorded_tax_name', $line->metadata['tax']['name'] ?? 'No VAT');
                        $line->setAttribute('purchase_order_number', $original['allocation']->order_number ?? null);
                        $line->setAttribute('requires_stock_return', $original['requires_stock_return'] ?? false);
                    }

                    return $line->makeHidden(['metadata']);
                }));

                // Publish explicit credit context rather than making internal accounting metadata a client contract.
                return $source->makeHidden(['metadata']);
            });
        }

        return Inertia::render('Documents/Form', ['type' => $type, 'contacts' => Contact::where('company_id', $c->id)->whereIn('type', in_array($type, ['bill', 'purchase_credit']) ? ['supplier', 'both'] : ['customer', 'both'])->orderBy('name')->get(), 'projects' => Project::where('company_id', $c->id)->get(), 'accounts' => $accounts, 'taxCodes' => TaxCode::where('company_id', $c->id)->where('active', true)->get(), 'sourceDocuments' => $sources, 'preselectedSourceId' => $r->integer('source_document_id') ?: null,
            'preselectedContactId' => $preselectedContract?->customer_id ?? $preselectedContact?->id,
            'preselectedProjectId' => $preselectedContract?->project_id ?? $preselectedProject?->id, 'preselectedTemplateId' => $preselectedTemplate?->id,
            'preselectedContractId' => $preselectedContract?->id,
            'serviceContracts' => $type === 'invoice' ? ServiceContract::where('company_id', $c->id)->where('status', 'active')
                ->orderBy('id')->get(['id', 'project_id', 'reference', 'agreed_on']) : [],
            'dimensionOptions' => $dimensions->options($c->id, $bound instanceof BusinessDocument && $bound->company_id === $c->id ? $bound : null),
            'studioSettings' => app(DocumentSettingsService::class)->options($c->id)] + app(DocumentRecoveryService::class)->options(
                $c->id, $r->user()->id, $type, $r->route('document') instanceof BusinessDocument ? $r->route('document')->id : null,
                $r->query('draft_id'), $r->boolean('new_draft')));
    }

    public function store(Request $r, CompanyContext $ctx, DocumentService $svc, string $type)
    {
        $c = $ctx->current($r);
        abort_unless(in_array($type, ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit'], true), 404);
        $d = $this->data($r, $type);
        $doc = DB::transaction(fn () => app(DocumentRecoveryService::class)->consume($d['draft_id'] ?? null, $c->id, $r->user()->id, $type, null,
            fn () => $svc->create($c->id, $d, $r->user()->id)));

        return redirect('/documents/view/'.$doc->id);
    }

    public function show(Request $r, CompanyContext $ctx, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        $document->load(['contact', 'lines.taxCode', 'attachments']);
        $document->setAttribute('draft_revision', $document->draftRevision());
        $document->setAttribute('accounting', $document->metadata['document_adjustments']['input'] ?? null);
        foreach ($document->lines as $line) {
            if (is_array($line->metadata['tax'] ?? null)) {
                // Historical tax labels/rates follow the saved line, not a later master-code edit.
                $line->setRelation('taxCode', new TaxCode($line->metadata['tax']));
            }
        }
        $document->setRelation('attachments', $document->attachments->map(fn ($attachment) => ['id' => $attachment->id, 'original_name' => $attachment->original_name, 'mime_type' => $attachment->mime_type, 'size' => $attachment->size, 'sha256' => $attachment->sha256, 'download_url' => '/attachments/'.$attachment->id.'/download']));

        $warnings = app(DocumentPresentationService::class)->viewModel($document)['warnings'];
        $document->makeHidden(['presentation_snapshot', 'metadata']);
        $payments = app(PaymentService::class);
        $paymentReviewRequired = $payments->requiresReview($c->id);
        $canRecordPayment = $paymentReviewRequired
            ? $payments->canPrepare($r->user(), $c->id, invoice: true)
            : $r->user()->hasPermission($c->id, 'payments.post');

        $recurring = null;
        if ($document->type === 'invoice' && $r->user()->hasPermission($c->id, 'billing.view')) {
            $occurrence = DB::table('invoice_occurrences as occurrence')->join('invoice_schedules as schedule', 'schedule.id', '=', 'occurrence.invoice_schedule_id')
                ->where('schedule.company_id', $c->id)->where('occurrence.business_document_id', $document->id)->first(['occurrence.invoice_schedule_id', 'occurrence.scheduled_on']);
            $scheduleId = $occurrence?->invoice_schedule_id
                ?? DB::table('invoice_schedules')->where('company_id', $c->id)->where('claimed_source_id', $document->id)->value('id');
            $recurring = $scheduleId ? ['href' => '/recurring-invoices/'.$scheduleId,
                'label' => $occurrence ? 'Billing occurrence '.$occurrence->scheduled_on : 'Recurring invoice schedule'] : null;
            if (! $recurring && $document->contact_id && in_array($document->status, \App\Services\RecurringInvoiceService::SOURCE_STATES, true)
                && ! ($document->metadata['recurring_invoice'] ?? false) && app(\App\Services\RecurringInvoiceService::class)->canPrepare($c, $r->user())) {
                $recurring = ['href' => '/recurring-invoices?source='.$document->id, 'label' => 'Set up recurring billing'];
            }
        }
        $stockReturnAvailable = $document->type === 'bill'
            && DB::table('inventory_bill_allocations')->where('business_document_id', $document->id)->exists();
        $canCreditOtherLines = false;
        if ($stockReturnAvailable && $document->status === 'posted' && $document->balance_minor > 0 && $r->user()->hasPermission($c->id, 'documents.create')) {
            $matcher = app(ProcurementBillMatcher::class);
            if ($matcher->usesAllocatedCredit($document)) {
                try {
                    $basis = $matcher->ordinaryCreditBasis($document);
                    $credited = app(DocumentLineVat::class)->credited($document);
                    $canCreditOtherLines = $document->lines->contains(fn ($line) => isset($basis[$line->id])
                        && ! $basis[$line->id]['requires_stock_return'] && $line->subtotal_minor > ($credited[$line->id] ?? 0));
                } catch (\DomainException) {
                    // Leave the separately reviewed warehouse return available.
                }
            }
        }

        return Inertia::render('Documents/Show', ['document' => $document, 'studioWarnings' => $warnings, 'recurring' => $recurring,
            'reservedAdvanceMinor' => $document->type === 'invoice' ? (int) DB::table('contract_advance_reviews')
                ->where('company_id', $c->id)->where('invoice_id', $document->id)->where('status', 'reserved')->sum('amount_minor') : 0,
            'requiresStockReturnForCredit' => $stockReturnAvailable, 'canCreditOtherLines' => $canCreditOtherLines,
            'linkedInventoryReturn' => $r->user()->hasPermission($c->id, 'inventory.view') ? $document->inventory_supplier_return_id : null,
            'supplierCreditSplit' => $document->metadata['supplier_recovery_plan'] ?? null,
            'supplierRecoveryId' => $document->inventory_supplier_return_id && $r->user()->hasPermission($c->id, 'payments.view')
                ? \App\Models\SupplierRecovery::where('company_id', $c->id)->where('business_document_id', $document->id)->value('id') : null,
            'supplierOffsets' => $document->type === 'bill' ? DB::table('supplier_recovery_settlements as settlement')
                ->join('supplier_recoveries as recovery', 'recovery.id', '=', 'settlement.supplier_recovery_id')
                ->join('business_documents as credit', 'credit.id', '=', 'recovery.business_document_id')
                ->where('settlement.company_id', $c->id)->where('settlement.target_bill_id', $document->id)->where('settlement.status', 'posted')
                ->orderBy('settlement.settled_on')->get(['settlement.id', 'settlement.settled_on', 'settlement.target_minor',
                    'settlement.reference', 'credit.id as credit_id', 'credit.number as credit_number']) : [],
            'classification' => app(FinancialDimensions::class)->labels($document),
            'displayStatus' => app(DocumentStatusService::class)->forDocument($document),
            'approvalAccess' => app(DocumentApprovalPolicy::class)->actions($document, $r->user()),
            'revisionAccess' => app(DocumentRevisionService::class)->capabilities($document, $r->user()),
            'revisions' => DocumentRevision::where('company_id', $c->id)->where('business_document_id', $document->id)->orderByDesc('revision_number')->get(['revision_number', 'prior_status', 'reason', 'actor_name', 'created_at', 'pdf_sha256']),
            'dailyOptions' => ['signatories' => Signatory::where('company_id', $c->id)->where('active', true)->where('authorized_user_id', $r->user()->id)->get(['id', 'name', 'title']),
                'cashAccounts' => $canRecordPayment ? Account::where('company_id', $c->id)->where('active', true)->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])->get(['id', 'code', 'name']) : [],
                'paymentReviewRequired' => $paymentReviewRequired, 'canRecordPayment' => $canRecordPayment,
                'today' => $c->localNow()->toDateString(), 'baseCurrency' => $c->base_currency, 'currencyConfiguration' => app(DocumentSettingsService::class)->currencyConfiguration($c->id),
                'paymentRate' => app(DocumentSettingsService::class)->resolveRate($c->id, $document->currency, $c->localNow()->toDateString())],
            'convertedInvoiceId' => $document->convertedInvoice()->where('company_id', $c->id)->value('id')]);
    }

    public function post(Request $r, CompanyContext $ctx, DocumentService $svc, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        if (in_array($document->type, ['quote', 'proforma'], true)) {
            abort_unless($r->user()->hasPermission($c->id, 'documents.approve'), 403);
        }
        $data = $r->validate(['expected_revision' => 'nullable|string|size:64'] + AnnualBudgetControl::CONFIRMATION_RULES);
        $svc->post($document, $r->user()->id, $data['expected_revision'] ?? null, $data);

        return back()->with('success', 'Document posted.');
    }

    public function edit(Request $r, CompanyContext $ctx, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($r->user()->hasPermission($c->id, 'documents.view'), 403);
        abort_unless($document->company_id === $c->id, 404);
        app(DocumentRevisionService::class)->assertEditable($document, $r->user());
        $this->assertStudioType($document);
        $document->load('lines');
        $warnings = app(DocumentPresentationService::class)->viewModel($document)['warnings'];
        $document->setAttribute('draft_revision', $document->draftRevision());
        $document->setAttribute('accounting', $document->metadata['document_adjustments']['input'] ?? null);
        $document->makeHidden(['presentation_snapshot', 'metadata']);

        return $this->create($r, $ctx, $document->type)->with('document', $document)->with('studioWarnings', $warnings);
    }

    public function update(Request $r, CompanyContext $ctx, DocumentService $svc, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($r->user()->hasPermission($c->id, 'documents.view'), 403);
        abort_unless($document->company_id === $c->id, 404);
        $this->assertStudioType($document);
        $data = $this->data($r, $document->type);
        DB::transaction(fn () => app(DocumentRecoveryService::class)->consume($data['draft_id'] ?? null, $c->id, $r->user()->id, $document->type, $document->id,
            fn () => $svc->updateDraft($document, $data, $r->user()->id), $data['document_revision'] ?? null));

        return redirect('/documents/view/'.$document->id)->with('success', 'Draft updated.');
    }

    public function preview(Request $r, CompanyContext $ctx, DocumentService $svc, DocumentPresentationService $presentation, string $type)
    {
        $c = $ctx->current($r);
        $document = $svc->preview($c->id, $this->data($r, $type));
        $model = $presentation->viewModel($document);

        return response()->json(['html' => view('documents.business', $model)->render(),
            'subtotal_minor' => $document->subtotal_minor, 'tax_minor' => $document->tax_minor, 'total_minor' => $document->total_minor,
            'warnings' => $model['warnings'], 'payment_schedule' => $model['payment_schedule'], 'calculation_hash' => $document->getAttribute('calculation_hash'), 'presentation_hash' => $document->getAttribute('presentation_hash')]);
    }

    public function previewDraft(Request $r, CompanyContext $ctx, DocumentService $svc, DocumentPresentationService $presentation, BusinessDocument $document)
    {
        $company = $ctx->current($r);
        abort_unless($document->company_id === $company->id, 404);
        abort_unless($r->user()->hasPermission($company->id, 'documents.view') && $r->user()->hasPermission($company->id, 'documents.create'), 403);
        app(DocumentRevisionService::class)->assertEditable($document, $r->user());
        $preview = $svc->preview($company->id, $this->data($r, $document->type), $document);
        $model = $presentation->viewModel($preview);

        return response()->json(['html' => view('documents.business', $model)->render(),
            'subtotal_minor' => $preview->subtotal_minor, 'tax_minor' => $preview->tax_minor, 'total_minor' => $preview->total_minor,
            'warnings' => $model['warnings'], 'payment_schedule' => $model['payment_schedule'], 'calculation_hash' => $preview->getAttribute('calculation_hash'), 'presentation_hash' => $preview->getAttribute('presentation_hash')]);
    }

    public function previewSaved(Request $r, CompanyContext $ctx, DocumentPresentationService $presentation, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        $document->load('lines');

        return response($presentation->html($document))->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'")
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function pdf(Request $r, CompanyContext $ctx, DocumentPresentationService $presentation, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        $document->load('lines');
        $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', $document->number).((int) $document->revision_number > 1 ? '-revision-'.$document->revision_number : '').'.pdf';

        return Pdf::loadHTML($presentation->html($document, true))->setPaper('a4')->setOptions([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultMediaType' => 'print',
        ])->download($filename);
    }

    /** Explicit PDF proof only: previewing never saves, numbers or posts a document. */
    public function previewPdf(Request $r, CompanyContext $ctx, DocumentService $service, DocumentPresentationService $presentation, string $type)
    {
        $company = $ctx->current($r);

        return $this->pdfProof($service->preview($company->id, $this->data($r, $type)), $presentation);
    }

    public function previewDraftPdf(Request $r, CompanyContext $ctx, DocumentService $service, DocumentPresentationService $presentation, BusinessDocument $document)
    {
        $company = $ctx->current($r);
        abort_unless($document->company_id === $company->id, 404);
        $this->assertStudioType($document);

        app(DocumentRevisionService::class)->assertEditable($document, $r->user());

        return $this->pdfProof($service->preview($company->id, $this->data($r, $document->type), $document), $presentation);
    }

    private function pdfProof(BusinessDocument $document, DocumentPresentationService $presentation)
    {
        return Pdf::loadHTML($presentation->html($document, true))->setPaper('a4')->setOptions([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultMediaType' => 'print',
        ])->stream('document-preview.pdf');
    }

    public function duplicate(Request $r, CompanyContext $ctx, DocumentService $svc, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        abort_unless($r->user()->hasPermission($c->id, 'documents.view') && $r->user()->hasPermission($c->id, 'documents.create'), 403);
        $this->assertStudioType($document);
        $draft = $svc->duplicate($document, $r->user()->id);

        return redirect('/documents/view/'.$draft->id.'/edit')->with('success', 'A new draft was created. Review it before finalising.');
    }

    public function convert(Request $r, CompanyContext $ctx, DocumentService $svc, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        abort_unless($r->user()->hasPermission($c->id, 'documents.view') && $r->user()->hasPermission($c->id, 'documents.create'), 403);
        $draft = $svc->convertToInvoice($document, $r->user()->id, $r->validate(['expected_revision' => 'nullable|string|size:64'])['expected_revision'] ?? null);

        return redirect('/documents/view/'.$draft->id.'/edit')->with('success', 'Invoice draft created. Review and post it separately when ready.');
    }

    private function data(Request $r, string $type): array
    {
        abort_unless(array_key_exists($type, DocumentPresentationService::TITLES), 404);
        $data = $r->validate([
            'contact_id' => 'nullable|integer', 'contact_mode' => 'nullable|in:existing,manual', 'customer' => 'nullable|array',
            'save_customer' => 'sometimes|boolean', 'source_document_id' => 'nullable|integer', 'project_id' => 'nullable|integer', 'service_contract_id' => 'nullable|integer|min:1',
            'issue_date' => 'required|date_format:Y-m-d', 'due_date' => 'nullable|date_format:Y-m-d',
            'currency' => 'required|string|size:3', 'exchange_rate' => 'nullable|numeric|min:0.00000001',
            'reference' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:10000', 'terms' => 'nullable|string|max:10000',
            'template_id' => 'nullable|integer', 'presentation' => 'sometimes|array', 'payment_terms' => 'sometimes|array',
            'draft_id' => 'nullable|uuid', 'document_revision' => 'nullable|integer|min:1',
            'accounting' => 'sometimes|array:account_id,sales_category,discount_type,discount_value,tax_code_id,tax_mode',
            'accounting.account_id' => 'nullable|integer', 'accounting.sales_category' => 'nullable|string|max:100',
            'accounting.discount_type' => 'required_with:accounting|in:none,percentage,fixed',
            'accounting.discount_value' => 'nullable|numeric|min:0', 'accounting.tax_code_id' => 'nullable|integer',
            'accounting.tax_mode' => 'nullable|in:document,line',
            'expected_revision' => 'nullable|string|size:64',
            'expected_calculation_hash' => 'nullable|string|size:64',
            'expected_presentation_hash' => 'nullable|string|size:64',
            'bank_account_ids' => 'sometimes|array|max:4', 'bank_account_ids.*' => 'integer|distinct',
            'signatory_ids' => 'sometimes|array|max:4', 'signatory_ids.*' => 'integer|distinct',
            'lines' => 'required|array|min:1|max:500', 'lines.*' => 'array:description,account_id,tax_code_id,quantity,unit_price,discount_rate,uom,brand,custom_values,product_id,source_line_id',
            'lines.*.description' => 'required_without:lines.*.source_line_id|nullable|string|max:4000', 'lines.*.account_id' => 'nullable|integer',
            'lines.*.product_id' => 'nullable|integer|min:1',
            'lines.*.source_line_id' => 'nullable|integer|min:1|distinct',
            'lines.*.tax_code_id' => 'nullable|integer', 'lines.*.quantity' => 'required_without:lines.*.source_line_id|nullable|numeric|min:.0001',
            'lines.*.unit_price' => 'required|numeric|min:0', 'lines.*.discount_rate' => 'nullable|numeric|min:0|max:1',
            'lines.*.uom' => 'nullable|string|max:100', 'lines.*.brand' => 'nullable|string|max:100',
            'lines.*.custom_values' => 'sometimes|array|max:3', 'lines.*.custom_values.*' => 'nullable|string|max:250',
        ] + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1'));
        $data['type'] = $type;
        $data['lines'] = collect($data['lines'])->map(fn ($line) => $line + ['unit_price_minor' => Money::fromDecimal($line['unit_price'])])->all();

        return $data;
    }

    private function assertStudioType(BusinessDocument $document): void
    {
        if (! in_array($document->type, ['invoice', 'bill', 'quote', 'proforma'], true)) {
            throw new \DomainException('Document Studio editing and duplication support quotations, proformas, sales invoices and bills. Use the source-credit workflow for this document type.');
        }
    }
}

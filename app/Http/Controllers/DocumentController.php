<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Contact;
use App\Models\Project;
use App\Models\TaxCode;
use App\Services\CompanyContext;
use App\Services\DocumentService;
use App\Services\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, string $type)
    {
        $c = $ctx->current($r);

        return Inertia::render('Documents/Index', ['type' => $type, 'documents' => BusinessDocument::with('contact')->where('company_id', $c->id)->where('type', $type)->latest('issue_date')->paginate(30)]);
    }

    public function create(Request $r, CompanyContext $ctx, string $type)
    {
        $c = $ctx->current($r);
        $accounts = Account::where('company_id', $c->id)->where('active', true)->orderBy('code')->get();
        $sources = collect();
        if (in_array($type, ['sales_credit', 'purchase_credit'], true)) {
            abort_unless($r->user()->hasPermission($c->id, 'documents.view'), 403);
            $sources = BusinessDocument::with(['contact', 'lines.taxCode'])->where('company_id', $c->id)
                ->where('type', $type === 'sales_credit' ? 'invoice' : 'bill')->where('status', 'posted')->where('balance_minor', '>', 0)->get();
            $credits = BusinessDocument::where('company_id', $c->id)->where('type', $type)->where('status', 'posted')
                ->whereIn('source_document_id', $sources->modelKeys())->get()->groupBy('source_document_id');
            $defaultAccount = $accounts->firstWhere('code', $type === 'sales_credit' ? '4000' : '6000');
            $sources = $sources->map(function ($source) use ($credits, $accounts, $defaultAccount) {
                $prior = $credits->get($source->id, collect());
                $sourceBuckets = $source->metadata['detail_subtotals'] ?? [];
                $remaining = [];
                foreach ($sourceBuckets as $accountId => $minor) {
                    $used = (int) $prior->sum(fn ($credit) => (int) ($credit->metadata['detail_subtotals'][$accountId] ?? 0));
                    $account = $accounts->firstWhere('id', (int) $accountId);
                    $remaining[] = ['account_id' => (int) $accountId, 'account_name' => $account?->name ?? 'Unavailable account',
                        'active' => (bool) $account, 'remaining_subtotal_minor' => max(0, (int) $minor - $used)];
                }
                $source->setAttribute('credit_context', ['provenance_available' => is_array($source->metadata['base_details'] ?? null) && $remaining !== [],
                    'remaining_accounts' => $remaining, 'remaining_tax_minor' => max(0, (int) $source->tax_minor - (int) $prior->sum('tax_minor'))]);
                $source->setRelation('lines', $source->lines->map(function ($line) use ($defaultAccount) {
                    $line->setAttribute('resolved_account_id', $line->account_id ?? $defaultAccount?->id);

                    return $line;
                }));

                // Publish explicit credit context rather than making internal accounting metadata a client contract.
                return $source->makeHidden(['metadata']);
            });
        }

        return Inertia::render('Documents/Form', ['type' => $type, 'contacts' => Contact::where('company_id', $c->id)->whereIn('type', in_array($type, ['bill', 'purchase_credit']) ? ['supplier', 'both'] : ['customer', 'both'])->orderBy('name')->get(), 'projects' => Project::where('company_id', $c->id)->get(), 'accounts' => $accounts, 'taxCodes' => TaxCode::where('company_id', $c->id)->where('active', true)->get(), 'sourceDocuments' => $sources, 'preselectedSourceId' => $r->integer('source_document_id') ?: null]);
    }

    public function store(Request $r, CompanyContext $ctx, DocumentService $svc, string $type)
    {
        $c = $ctx->current($r);
        abort_unless(in_array($type, ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit'], true), 404);
        $d = $r->validate(['contact_id' => 'nullable|integer', 'source_document_id' => 'nullable|integer', 'project_id' => 'nullable|integer', 'issue_date' => 'required|date', 'due_date' => 'nullable|date', 'currency' => 'required|string|size:3', 'exchange_rate' => 'required|numeric|min:0.00000001', 'reference' => 'nullable|string', 'notes' => 'nullable|string', 'terms' => 'nullable|string', 'lines' => 'required|array|min:1', 'lines.*.description' => 'required|string', 'lines.*.account_id' => 'nullable|integer', 'lines.*.tax_code_id' => 'nullable|integer', 'lines.*.quantity' => 'required|numeric|min:.0001', 'lines.*.unit_price' => 'required|numeric|min:0', 'lines.*.discount_rate' => 'nullable|numeric|min:0|max:1', 'lines.*.uom' => 'nullable|string', 'lines.*.brand' => 'nullable|string']);
        $d['type'] = $type;
        $d['lines'] = collect($d['lines'])->map(fn ($x) => $x + ['unit_price_minor' => Money::fromDecimal($x['unit_price'])])->all();
        $doc = $svc->create($c->id, $d, $r->user()->id);

        return redirect('/documents/view/'.$doc->id);
    }

    public function show(Request $r, CompanyContext $ctx, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        $document->load(['contact', 'lines.taxCode', 'attachments']);
        $document->setRelation('attachments', $document->attachments->map(fn ($attachment) => ['id' => $attachment->id, 'original_name' => $attachment->original_name, 'mime_type' => $attachment->mime_type, 'size' => $attachment->size, 'sha256' => $attachment->sha256, 'download_url' => '/attachments/'.$attachment->id.'/download']));

        return Inertia::render('Documents/Show', ['document' => $document]);
    }

    public function post(Request $r, CompanyContext $ctx, DocumentService $svc, BusinessDocument $document)
    {
        $c = $ctx->current($r);
        abort_unless($document->company_id === $c->id, 404);
        $svc->post($document, $r->user()->id);

        return back()->with('success', 'Document posted.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Contact;
use App\Models\Payment;
use App\Models\WithholdingRule;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\Money;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PaymentController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, PaymentService $svc)
    {
        $c = $ctx->current($r);

        return Inertia::render('Payments/Index', ['currencyConfiguration' => app(DocumentSettingsService::class)->currencyConfiguration($c->id),
            'reviewRequired' => $svc->requiresReview($c->id), 'payments' => Payment::with('allocations.document')->where('company_id', $c->id)->latest('payment_date')->paginate(30),
            'withholdingRules' => WithholdingRule::where('company_id', $c->id)->whereNotNull('approved_by')->orderBy('name')
                ->orderByDesc('effective_from')->get(['id', 'code', 'name', 'direction', 'authority', 'rate', 'effective_from', 'effective_to']),
            'contacts' => Contact::where('company_id', $c->id)->get(), 'cashAccounts' => Account::where('company_id', $c->id)->whereIn('subtype', ['cash', 'bank'])->get(),
            'documents' => BusinessDocument::with('contact')->where('company_id', $c->id)->whereIn('type', ['invoice', 'bill'])->where('status', 'posted')->where('balance_minor', '>', 0)->get()]);
    }

    public function store(Request $r, CompanyContext $ctx, PaymentService $svc)
    {
        $c = $ctx->current($r);
        $actor = $r->user();
        $canPost = $actor->hasPermission($c->id, 'payments.post');
        $hasWithholding = collect($r->input('allocations', []))->contains(fn ($allocation) => is_array($allocation) && isset($allocation['withholding']));
        $prepare = $hasWithholding || $r->boolean('request_review') || $svc->requiresReview($c->id);
        abort_unless($prepare ? $svc->canPrepare($actor, $c->id) : $canPost, 403);
        $d = $r->validate([
            'direction' => 'required|in:receipt,payment', 'contact_id' => 'nullable|integer', 'payment_date' => 'required|date',
            'currency' => 'required|string|size:3', 'exchange_rate' => 'required|numeric|min:0.00000001', 'amount' => 'required|numeric|min:.01',
            'cash_account_id' => 'required|integer', 'reference' => 'nullable|string|max:255', 'allocations' => 'sometimes|array|max:200',
            'allocations.*.document_id' => 'required|integer|distinct', 'allocations.*.document_amount' => 'required|numeric|min:0.01',
            'allocations.*.payment_amount' => 'nullable|numeric|min:0.01',
            'allocations.*.withholding' => 'nullable|array:rule_id,basis,evidence_reference,exchange_rate',
            'allocations.*.withholding.rule_id' => 'required_with:allocations.*.withholding|integer|min:1',
            'allocations.*.withholding.basis' => ['required_with:allocations.*.withholding', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'allocations.*.withholding.evidence_reference' => 'required_with:allocations.*.withholding|string|max:160',
            'allocations.*.withholding.exchange_rate' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
        ]);
        $d['amount_minor'] = Money::fromDecimal($d['amount']);
        $d['allocations'] = collect($d['allocations'] ?? [])->map(fn ($x) => [
            'document_id' => $x['document_id'], 'document_amount_minor' => Money::fromDecimal($x['document_amount']),
            'payment_amount_minor' => Money::fromDecimal($x['payment_amount'] ?? $x['document_amount']),
        ] + (isset($x['withholding']) ? ['withholding' => [
            'rule_id' => (int) $x['withholding']['rule_id'], 'basis_minor' => Money::fromDecimal($x['withholding']['basis']),
            'evidence_reference' => $x['withholding']['evidence_reference'], 'exchange_rate' => $x['withholding']['exchange_rate'] ?? null,
        ]] : []))->all();
        if ($prepare) {
            $svc->prepare($c->id, $d, $actor);

            return redirect('/payments/review')->with('success', 'Payment sent for independent review.');
        }
        $svc->post($c->id, $d, $actor->id);

        return back()->with('success', 'Payment posted.');
    }
}

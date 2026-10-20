<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Contact;
use App\Models\Payment;
use App\Services\CompanyContext;
use App\Services\Money;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PaymentController extends Controller
{
    public function index(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);

        return Inertia::render('Payments/Index', ['payments' => Payment::with('allocations.document')->where('company_id', $c->id)->latest('payment_date')->paginate(30), 'contacts' => Contact::where('company_id', $c->id)->get(), 'cashAccounts' => Account::where('company_id', $c->id)->whereIn('subtype', ['cash', 'bank'])->get(), 'documents' => BusinessDocument::with('contact')->where('company_id', $c->id)->whereIn('type', ['invoice', 'bill'])->where('status', 'posted')->where('balance_minor', '>', 0)->get()]);
    }

    public function store(Request $r, CompanyContext $ctx, PaymentService $svc)
    {
        $c = $ctx->current($r);
        $d = $r->validate(['direction' => 'required|in:receipt,payment', 'contact_id' => 'nullable|integer', 'payment_date' => 'required|date', 'currency' => 'required|string|size:3', 'exchange_rate' => 'required|numeric|min:0.00000001', 'amount' => 'required|numeric|min:.01', 'cash_account_id' => 'required|integer', 'reference' => 'nullable|string', 'allocations' => 'sometimes|array|max:200', 'allocations.*.document_id' => 'required|integer|distinct', 'allocations.*.document_amount' => 'required|numeric|min:0.01', 'allocations.*.payment_amount' => 'nullable|numeric|min:0.01']);
        $d['amount_minor'] = Money::fromDecimal($d['amount']);
        $d['allocations'] = collect($d['allocations'] ?? [])->map(fn ($x) => ['document_id' => $x['document_id'], 'document_amount_minor' => Money::fromDecimal($x['document_amount']), 'payment_amount_minor' => Money::fromDecimal($x['payment_amount'] ?? $x['document_amount'])])->all();
        $svc->post($c->id, $d, $r->user()->id);

        return back()->with('success','Payment posted.');
    }
}

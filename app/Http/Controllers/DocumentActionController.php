<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentSigningService;
use App\Services\Money;
use App\Services\PaymentService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentActionController extends Controller
{
    private function owned(Request $request, CompanyContext $context, BusinessDocument $document): void
    {
        abort_unless($document->company_id === $context->current($request)->id, 404);
    }

    public function reviewSignature(Request $request, CompanyContext $context, BusinessDocument $document, DocumentSigningService $service)
    {
        $this->owned($request, $context, $document);
        $data = $request->validate(['signatory_id' => 'required|integer']);
        $review = $service->review($document, $request->user(), $data['signatory_id']);

        return response()->json(['html' => app(DocumentPresentationService::class)->html($review['document']), 'hash' => $review['hash']]);
    }

    public function sign(Request $request, CompanyContext $context, BusinessDocument $document, DocumentSigningService $service)
    {
        $this->owned($request, $context, $document);
        $data = $request->validate(['signatory_id' => 'required|integer', 'expected_signature_hash' => 'required|string|size:64', 'facsimile_acknowledged' => 'required|accepted']);
        $service->sign($document, $request->user(), $data['signatory_id'], $data['expected_signature_hash']);

        return redirect('/documents/view/'.$document->id)->with('success', 'Document signed. Approval and posting are separate actions.');
    }

    /** Same-currency shortcut; full allocation still uses PaymentService carrying-value and FX rules. */
    public function payment(Request $request, CompanyContext $context, BusinessDocument $document, PaymentService $service)
    {
        $this->owned($request, $context, $document);
        $actor = $request->user();
        abort_unless($actor->hasPermission($document->company_id, 'documents.view'), 403);
        $canPost = $actor->hasPermission($document->company_id, 'payments.post');
        $prepare = $request->boolean('request_review') || $service->requiresReview($document->company_id);
        abort_unless($prepare ? $service->canPrepare($actor, $document->company_id, invoice: true) : $canPost, 403);
        $data = $request->validate(['mode' => 'required|in:full,partial,manual,percentage',
            'amount' => 'exclude_unless:mode,partial,manual|required|numeric|min:0.01',
            'percentage' => ['exclude_unless:mode,percentage', 'required', 'numeric', 'min:0.01', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/D'],
            'cash_account_id' => 'required|integer',
            'payment_date' => 'required|date', 'exchange_rate' => 'required|numeric|min:0.00000001', 'reference' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:2000',
            'expected_balance_minor' => 'required|integer|min:1', 'confirmed' => 'required|accepted']);
        DB::transaction(function () use ($actor, $document, $data, $service, $prepare) {
            $locked = BusinessDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            if ($locked->type !== 'invoice' || $locked->status !== 'posted' || $locked->balance_minor <= 0) {
                throw new DomainException('Record a receipt only against a posted sales invoice with an outstanding balance.');
            }
            if ((int) $data['expected_balance_minor'] !== (int) $locked->balance_minor) {
                throw new DomainException('The outstanding amount changed. Reload the invoice before recording payment.');
            }
            $minor = match ($data['mode']) {
                'full' => (int) $locked->balance_minor,
                'percentage' => Money::proportion((int) $locked->total_minor, Money::fromDecimal($data['percentage']), 10000),
                default => Money::fromDecimal($data['amount']),
            };
            if ($minor <= 0 || $minor > (int) $locked->balance_minor) {
                throw new DomainException('Enter a payment greater than zero and no greater than the outstanding balance. Percentage payments use the invoice total.');
            }
            $settlement = $data + ['direction' => 'receipt', 'contact_id' => $locked->contact_id,
                'currency' => $locked->currency, 'amount_minor' => $minor,
                'allocations' => [['document_id' => $locked->id, 'document_amount_minor' => $minor, 'payment_amount_minor' => $minor]]];
            if ($prepare) {
                $service->prepare($locked->company_id, $settlement, $actor, $locked->id);

                return;
            }
            $payment = $service->post($locked->company_id, $settlement, $actor->id);
            app(AuditService::class)->record('document.payment_recorded', $locked, [], ['payment_id' => $payment->id, 'amount_minor' => $minor, 'currency' => $locked->currency], [], $locked->company_id, $actor->id);
        });

        if ($prepare) {
            return redirect('/payments/review')->with('success', 'Invoice receipt sent for independent review.');
        }

        return redirect('/documents/view/'.$document->id)->with('success', 'Payment recorded and allocated. The invoice balance is updated through accounting.');
    }

    public function approve(Request $request, CompanyContext $context, BusinessDocument $document, DocumentLifecycleService $service)
    {
        $this->owned($request, $context, $document);
        $data = $request->validate(['expected_revision' => 'required|string|size:64', 'confirmed' => 'required|accepted']);
        $service->approve($document, $request->user(), $data['expected_revision']);

        return redirect('/documents/view/'.$document->id)->with('success', 'Document approved. Posting and payment remain separate actions.');
    }

    public function cancel(Request $request, CompanyContext $context, BusinessDocument $document, DocumentLifecycleService $service)
    {
        $this->owned($request, $context, $document);
        $data = $request->validate(['reason' => 'required|string|min:5|max:1000', 'confirmed' => 'required|accepted']);
        $service->cancelUnposted($document, $request->user(), $data['reason']);

        return redirect('/documents/view/'.$document->id)->with('success', 'Unposted document cancelled and retained for audit. A cancelled converted draft releases its source for a new conversion.');
    }
}

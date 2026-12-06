<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Contact;
use App\Models\ProcurementQuote;
use App\Models\ProcurementRfq;
use App\Models\ProcurementRfqLine;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ProcurementQuoteWorkflow
{
    public function __construct(
        private ProcurementService $procurement,
        private SequenceService $numbers,
        private FinancialDimensions $dimensions,
        private AuditService $audit,
    ) {}

    public function open(Company $company, User $actor, array $data): ProcurementRfq
    {
        $this->authorize($company, $actor, 'request');
        $date = $company->localNow()->toDateString();
        if (isset($data['responses_due_on']) && $data['responses_due_on'] < $date) {
            throw new DomainException('The response deadline cannot precede the date of the RFQ.');
        }

        return DB::transaction(function () use ($company, $actor, $data, $date) {
            $project = isset($data['project_id']) ? Project::where('company_id', $company->id)
                ->whereNotIn('status', ['archived', 'cancelled'])->findOrFail($data['project_id']) : null;
            $rfq = ProcurementRfq::create([
                'company_id' => $company->id, 'project_id' => $project?->id,
                'number' => $this->numbers->next($company->id, 'procurement_rfq', 'RFQ-'),
                'purpose' => $data['purpose'], 'status' => 'open', 'requested_on' => $date,
                'responses_due_on' => $data['responses_due_on'] ?? null, 'created_by' => $actor->id,
            ] + $this->dimensions->attributes($company->id, $data));
            $rfq->lines()->createMany(array_map(fn ($line) => $this->procurement->scopeLine($company, $line), $data['lines']));
            $this->audit->record('procurement.rfq_opened', $rfq, after: ['number' => $rfq->number], companyId: $company->id, userId: $actor->id);

            return $rfq;
        }, 3);
    }

    public function recordQuote(Company $company, User $actor, ProcurementRfq $rfq, array $data): ProcurementQuote
    {
        $this->authorize($company, $actor, 'request');
        if ($data['quoted_on'] > $company->localNow()->toDateString()
            || (isset($data['valid_until']) && $data['valid_until'] < $data['quoted_on'])
            || (isset($data['delivery_on']) && $data['delivery_on'] < $data['quoted_on'])) {
            throw new DomainException('Check the quotation date, validity and expected delivery dates.');
        }

        return DB::transaction(function () use ($company, $actor, $rfq, $data) {
            $rfq = $this->lock($company, $rfq, 'open');
            $supplier = Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])->findOrFail($data['supplier_id']);
            $scope = $rfq->lines()->get();
            $rates = collect($data['lines'])->keyBy('line_id');
            if (count($data['lines']) !== $scope->count() || $rates->count() !== $scope->count()
                || $scope->pluck('id')->diff($rates->keys())->isNotEmpty()) {
                throw new DomainException('Record exactly one price for every line in this RFQ.');
            }
            $pricing = [
                'currency' => $data['currency'], 'exchange_rate' => $data['exchange_rate'],
                'lines' => $scope->map(fn (ProcurementRfqLine $line) => $this->purchaseLine(
                    $line, $rates[$line->id]['unit_price'], $rates[$line->id]['tax_code_id'] ?? null
                ))->all(),
            ];
            [$lines, $total, $base] = $this->procurement->pricedLines($company, $pricing, $data['quoted_on']);
            $quote = $rfq->quotes()->create([
                'company_id' => $company->id, 'supplier_id' => $supplier->id, 'created_by' => $actor->id,
                'reference' => trim($data['reference']), 'quoted_on' => $data['quoted_on'], 'valid_until' => $data['valid_until'] ?? null,
                'delivery_on' => $data['delivery_on'] ?? null, 'currency' => $data['currency'], 'exchange_rate' => $data['exchange_rate'],
                'total_minor' => $total, 'base_total_minor' => $base, 'terms' => $data['terms'] ?? null,
            ]);
            $quote->lines()->createMany(array_map(fn ($line, $scopeLine) => [
                'procurement_rfq_line_id' => $scopeLine->id, 'tax_code_id' => $line['tax_code_id'],
                'unit_price_minor' => $line['unit_price_minor'], 'tax_rate' => $line['tax_rate'],
            ], $lines, $scope->all()));
            $this->audit->record('procurement.quote_recorded', $quote, after: [
                'rfq_id' => $rfq->id, 'reference' => $quote->reference, 'base_total_minor' => $base,
            ], companyId: $company->id, userId: $actor->id);

            return $quote;
        }, 3);
    }

    public function select(Company $company, User $actor, ProcurementRfq $rfq, int $quoteId, string $reason): void
    {
        $this->authorize($company, $actor, 'approve');
        $reason = $this->reason($reason);
        DB::transaction(function () use ($company, $actor, $rfq, $quoteId, $reason) {
            $rfq = $this->lock($company, $rfq, 'open');
            $quote = $rfq->quotes()->where('company_id', $company->id)->findOrFail($quoteId);
            abort_unless($rfq->created_by && $quote->created_by && $rfq->created_by !== $actor->id && $quote->created_by !== $actor->id,
                403, 'A different user must select the supplier quote.');
            if ($quote->hasExpired($company->localNow()->toDateString())) {
                throw new DomainException('The supplier quote has expired.');
            }
            if ($rfq->quotes()->where('supplier_id', $quote->supplier_id)->where('id', '>', $quote->id)
                ->get(['supplier_id', 'reference'])->contains(fn (ProcurementQuote $newer) => $newer->referenceKey() === $quote->referenceKey())) {
                throw new DomainException('A newer entry exists for this supplier quote reference.');
            }
            $rfq->update(['status' => 'selected', 'selected_quote_id' => $quote->id, 'selected_by' => $actor->id,
                'selected_at' => now(), 'selection_reason' => $reason]);
            $this->audit->record('procurement.rfq_selected', $rfq, after: [
                'quote_id' => $quote->id, 'reason' => $reason, 'base_total_minor' => $quote->base_total_minor,
            ], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function reopen(Company $company, User $actor, ProcurementRfq $rfq, string $reason): void
    {
        $this->authorize($company, $actor, 'approve');
        $reason = $this->reason($reason);
        DB::transaction(function () use ($company, $actor, $rfq, $reason) {
            $rfq = $this->lock($company, $rfq, 'selected');
            abort_unless($rfq->created_by && $rfq->created_by !== $actor->id, 403);
            $prior = $rfq->only(['selected_quote_id', 'selected_by', 'selected_at', 'selection_reason']);
            $rfq->update(['status' => 'open', 'selected_quote_id' => null, 'selected_by' => null, 'selected_at' => null, 'selection_reason' => null]);
            $this->audit->record('procurement.rfq_reopened', $rfq, $prior, ['reason' => $reason], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function requisition(Company $company, User $actor, ProcurementRfq $rfq): PurchaseRequest
    {
        $this->authorize($company, $actor, 'request');

        return DB::transaction(function () use ($company, $actor, $rfq) {
            $rfq = $this->lock($company, $rfq, 'selected');
            abort_unless($rfq->created_by === $actor->id, 403, 'The RFQ preparer must submit the requisition.');
            $quote = $rfq->quotes()->where('company_id', $company->id)->with('lines')->findOrFail($rfq->selected_quote_id);
            if ($quote->hasExpired($company->localNow()->toDateString())) {
                throw new DomainException('The supplier quote has expired. Reopen the RFQ and record updated terms.');
            }
            $rates = $quote->lines->keyBy('procurement_rfq_line_id');
            $data = $rfq->only(['purpose', 'project_id', ...FinancialDimensions::FIELDS]) + $quote->only(['supplier_id', 'currency', 'exchange_rate']);
            $data['lines'] = $rfq->lines->map(fn (ProcurementRfqLine $line) => $this->purchaseLine(
                $line, Money::toDecimal($rates[$line->id]->unit_price_minor), $rates[$line->id]->tax_code_id
            ))->all();
            $request = $this->procurement->submit($company, $actor, $data, $quote);
            $rfq->update(['status' => 'requisition']);
            $this->audit->record('procurement.rfq_requisition_submitted', $rfq, after: [
                'quote_id' => $quote->id, 'requisition_id' => $request->id,
            ], companyId: $company->id, userId: $actor->id);

            return $request;
        }, 3);
    }

    private function authorize(Company $company, User $actor, string $action): void
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.view')
            && $actor->hasPermission($company->id, 'procurement.'.$action), 403);
    }

    private function lock(Company $company, ProcurementRfq $rfq, string $status): ProcurementRfq
    {
        $rfq = ProcurementRfq::where('company_id', $company->id)->lockForUpdate()->findOrFail($rfq->id);
        if ($rfq->status !== $status) {
            throw new DomainException('The RFQ has changed. Reload it before taking another action.');
        }

        return $rfq;
    }

    private function reason(string $reason): string
    {
        if (mb_strlen(trim($reason)) < 8 || mb_strlen($reason) > 500) {
            throw new DomainException('Give a reason between 8 and 500 characters.');
        }

        return trim($reason);
    }

    private function purchaseLine(ProcurementRfqLine $line, string $price, ?int $taxCode): array
    {
        return $line->only(['product_id', 'account_id', 'description', 'uom']) + [
            'quantity' => Money::toDecimal($line->quantity_units, 4), 'unit_price' => $price, 'tax_code_id' => $taxCode,
        ];
    }
}

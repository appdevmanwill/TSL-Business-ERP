<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Display states describe recorded accounting facts; they never mutate document state. */
class DocumentStatusService
{
    public const OPTIONS = [
        'draft' => 'Draft', 'approved' => 'Approved', 'converted' => 'Converted',
        'outstanding' => 'Outstanding', 'partially_paid' => 'Partially Paid', 'overdue' => 'Overdue',
        'paid' => 'Paid', 'credited' => 'Credited',
        'cancelled' => 'Cancelled / Archived',
    ];

    public function paymentQuery(int $companyId): QueryBuilder
    {
        return DB::table('payment_allocations as status_allocations')->join('payments as status_payments', 'status_payments.id', '=', 'status_allocations.payment_id')
            ->selectRaw('COALESCE(SUM(status_allocations.document_amount_minor), 0)')
            ->whereColumn('status_allocations.business_document_id', 'business_documents.id')
            ->where('status_payments.company_id', $companyId)->where('status_payments.status', 'posted')
            ->where(function ($query) {
                $query->where(fn ($q) => $q->where('business_documents.type', 'invoice')->where('status_payments.direction', 'receipt'))
                    ->orWhere(fn ($q) => $q->where('business_documents.type', 'bill')->where('status_payments.direction', 'payment'));
            });
    }

    public function creditQuery(int $companyId): QueryBuilder
    {
        return DB::table('business_documents as status_credits')->selectRaw('COALESCE(SUM(status_credits.total_minor), 0)')
            ->whereColumn('status_credits.source_document_id', 'business_documents.id')->where('status_credits.company_id', $companyId)
            ->where('status_credits.status', 'posted')->where(function ($query) {
                $query->where(fn ($q) => $q->where('business_documents.type', 'invoice')->where('status_credits.type', 'sales_credit'))
                    ->orWhere(fn ($q) => $q->where('business_documents.type', 'bill')->where('status_credits.type', 'purchase_credit'));
            });
    }

    public function convertedQuery(int $companyId): QueryBuilder
    {
        return DB::table('business_documents as status_invoice')->select('status_invoice.id')
            ->whereColumn('status_invoice.converted_from_document_id', 'business_documents.id')
            ->where('status_invoice.company_id', $companyId)->where('status_invoice.type', 'invoice')->limit(1);
    }

    public function withFacts(Builder $query, int $companyId): Builder
    {
        return $query->addSelect(['paid_allocation_minor' => $this->paymentQuery($companyId),
            'applied_credit_minor' => $this->creditQuery($companyId), 'converted_invoice_id' => $this->convertedQuery($companyId)]);
    }

    private function postedFinancial(Builder $query): Builder
    {
        return $query->whereIn('business_documents.type', ['invoice', 'bill'])->whereIn('business_documents.status', ['posted', 'paid']);
    }

    private function hasPayment(Builder $query, int $companyId, bool $positive): Builder
    {
        $payments = $this->paymentQuery($companyId);

        return $query->whereRaw('('.$payments->toSql().') '.($positive ? '> 0' : '= 0'), $payments->getBindings());
    }

    private function hasCredit(Builder $query, int $companyId, bool $positive): Builder
    {
        $credits = $this->creditQuery($companyId);

        return $query->whereRaw('('.$credits->toSql().') '.($positive ? '> 0' : '= 0'), $credits->getBindings());
    }

    private function notOverdue(Builder $query, string $today): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('business_documents.due_date')->orWhere('business_documents.due_date', '>=', $today));
    }

    /** Filters use the same precedence as the visible primary badge. */
    public function filter(Builder $query, string $status, int $companyId, string $today): Builder
    {
        return $query->where(function (Builder $query) use ($status, $companyId, $today) {
            switch ($status) {
                case 'draft':
                    $query->where('business_documents.status', 'draft');
                    break;
                case 'cancelled':
                    $query->where('business_documents.status', 'cancelled');
                    break;
                case 'approved':
                    $query->where('business_documents.status', 'approved');
                    $conversion = $this->convertedQuery($companyId);
                    $query->whereNotExists($conversion);
                    break;
                case 'converted':
                    $query->whereIn('business_documents.type', ['quote', 'proforma'])->where('business_documents.status', 'approved');
                    $conversion = $this->convertedQuery($companyId);
                    $query->whereExists($conversion);
                    break;
                case 'overdue':
                    $this->postedFinancial($query)->where('business_documents.balance_minor', '>', 0)->where('business_documents.due_date', '<', $today);
                    break;
                case 'outstanding':
                case 'partially_paid':
                    $this->notOverdue($this->postedFinancial($query)->where('business_documents.balance_minor', '>', 0), $today);
                    $this->hasPayment($query, $companyId, $status === 'partially_paid');
                    break;
                case 'paid':
                    $this->postedFinancial($query)->where('business_documents.balance_minor', '<=', 0)->where(function ($q) use ($companyId) {
                        $this->hasCredit($q, $companyId, false)->orWhere(fn ($q) => $this->hasPayment($q, $companyId, true));
                    });
                    break;
                case 'credited':
                    $query->where(fn ($q) => $q->whereIn('business_documents.type', ['sales_credit', 'purchase_credit'])->where('business_documents.status', 'posted'))
                        ->orWhere(function ($q) use ($companyId) {
                            $this->postedFinancial($q)->where('business_documents.balance_minor', '<=', 0);
                            $this->hasCredit($q, $companyId, true);
                            $this->hasPayment($q, $companyId, false);
                        });
                    break;
            }
        });
    }

    public function describe(BusinessDocument $document, string $today): array
    {
        $paid = (int) ($document->paid_allocation_minor ?? 0);
        $credited = (int) ($document->applied_credit_minor ?? 0);
        $financial = in_array($document->type, ['invoice', 'bill'], true) && in_array($document->status, ['posted', 'paid'], true);
        $overdue = $financial && $document->balance_minor > 0 && $document->due_date && $document->due_date->toDateString() < $today;
        $secondary = [];
        $key = match (true) {
            $document->status === 'draft' => 'draft',
            in_array($document->type, ['quote', 'proforma'], true) && $document->status === 'approved' => $document->converted_invoice_id ? 'converted' : 'approved',
            in_array($document->type, ['sales_credit', 'purchase_credit'], true) && $document->status === 'posted' => 'credited',
            $financial && $document->balance_minor <= 0 && $credited > 0 && $paid === 0 => 'credited',
            $financial && $document->balance_minor <= 0 => 'paid',
            (bool) $overdue => 'overdue',
            $financial && $paid > 0 => 'partially_paid',
            $financial => 'outstanding',
            default => $document->status,
        };
        if ($key === 'overdue' && $paid > 0) {
            $secondary[] = ['key' => 'partially_paid', 'label' => 'Partially paid'];
        }
        if ($credited > 0 && $key !== 'credited') {
            $secondary[] = ['key' => 'credit_applied', 'label' => 'Credit applied'];
        }

        return ['key' => $key, 'label' => $key === 'draft' && $document->type === 'invoice' ? 'Pending Approval' : (self::OPTIONS[$key] ?? ucfirst(str_replace('_', ' ', $key))),
            'tone' => match ($key) {
                'draft' => 'neutral', 'overdue' => 'danger', 'paid', 'approved' => 'success', 'partially_paid' => 'warning', default => 'info'
            },
            'secondary' => $secondary, 'is_overdue' => (bool) $overdue,
            'total_minor' => (int) $document->total_minor, 'paid_minor' => $paid,
            'credited_minor' => $credited, 'outstanding_minor' => (int) $document->balance_minor,
            'paid_percentage' => $this->percentage($paid, (int) $document->total_minor),
            'outstanding_percentage' => $this->percentage((int) $document->balance_minor, (int) $document->total_minor),
            'signature_status' => $document->signature_confirmation ? 'signed' : 'pending_signature',
            'signed_at' => $document->signature_confirmation['signed_at'] ?? $document->signature_confirmation['confirmed_at'] ?? null];
    }

    private function percentage(int $minor, int $total): string
    {
        if ($total <= 0) {
            return '0.00';
        }
        $minor = min($total, max(0, $minor));
        $basisPoints = Money::proportion(10000, $minor, $total);
        // Tiny residuals must not appear fully settled merely because percentages round.
        if ($minor > 0 && $basisPoints === 0) {
            return '<0.01';
        }
        if ($minor < $total && $basisPoints === 10000) {
            return '>99.99';
        }

        return Money::toDecimal($basisPoints);
    }

    public function forDocument(BusinessDocument $document): array
    {
        $query = BusinessDocument::query()->select('business_documents.*')->where('company_id', $document->company_id)->whereKey($document->id);
        $fresh = $this->withFacts($query, $document->company_id)->firstOrFail();

        $status = $this->describe($fresh, Company::findOrFail($document->company_id)->localNow()->toDateString());
        $status['payment_history'] = DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payment_allocations.business_document_id', $document->id)->where('payments.company_id', $document->company_id)
            ->where('payments.status', 'posted')->orderBy('payments.payment_date')->orderBy('payments.id')
            ->get(['payments.id', 'payments.payment_no', 'payments.payment_date', 'payments.currency', 'payments.reference',
                'payment_allocations.document_amount_minor as amount_minor'])->map(fn ($row) => (array) $row)->all();

        return $status;
    }
}

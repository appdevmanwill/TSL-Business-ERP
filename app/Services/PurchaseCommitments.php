<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\PurchaseRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PurchaseCommitments
{
    public function requestValue(PurchaseRequest $request, ?array $accountIds = null): int
    {
        $net = SupportedMinor::sum($request->lines
            ->filter(fn ($line) => $accountIds === null || in_array((int) $line->account_id, $accountIds, true))
            ->map(fn ($line) => Money::multiply($line->unit_price_minor, Money::toDecimal($line->quantity_units, 4))));

        return Money::baseAmount($net, $request->exchange_rate);
    }

    public function position(Company $company, string $asOf, array $scope, ?array $accountIds = null, bool $lock = false, ?PurchaseRequest $replacement = null): array
    {
        $end = CarbonImmutable::parse($asOf, $company->localNow()->getTimezone())->endOfDay()->setTimezone(config('app.timezone'));
        $approved = PurchaseRequest::where('company_id', $company->id)->where($scope)->whereNotNull('review_limit_minor')
            ->where('reviewed_at', '<=', $end)->where(fn ($query) => $query->whereNull('withdrawn_at')->orWhere('withdrawn_at', '>', $end))
            ->with(['lines' => fn ($query) => $query->when($accountIds !== null, fn ($q) => $q->whereIn('account_id', $accountIds))->when($lock, fn ($q) => $q->sharedLock()),
                'order' => fn ($query) => $query->when($lock, fn ($q) => $q->sharedLock())])
            ->when($lock, fn ($query) => $query->sharedLock())->lazyById();
        $purchaseScope = array_combine(array_map(fn ($field) => 'pr.'.$field, array_keys($scope)), array_values($scope));
        $receipts = DB::table('purchase_receipt_lines as line')->join('purchase_receipts as receipt', 'receipt.id', '=', 'line.purchase_receipt_id')
            ->join('purchase_orders as po', 'po.id', '=', 'receipt.purchase_order_id')->join('purchase_requests as pr', 'pr.id', '=', 'po.purchase_request_id')
            ->where('receipt.company_id', $company->id)->where('po.company_id', $company->id)->where('pr.company_id', $company->id)
            ->where($purchaseScope)->where('receipt.received_on', '<=', $asOf);
        $received = (clone $receipts)
            ->groupBy('line.purchase_request_line_id')->selectRaw('line.purchase_request_line_id, SUM(line.quantity_units) AS units')
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('units', 'purchase_request_line_id');
        $corrected = (clone $receipts)->join('purchase_receipt_corrections as correction', 'correction.purchase_receipt_line_id', '=', 'line.id')
            ->where('correction.company_id', $company->id)->where('correction.status', 'approved')->where('correction.reviewed_at', '<=', $end)
            ->groupBy('line.purchase_request_line_id')->selectRaw('line.purchase_request_line_id, SUM(correction.quantity_units) AS units')
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('units', 'purchase_request_line_id');
        $supplierReturns = $receipts->join('inventory_operations as returned', 'returned.purchase_receipt_line_id', '=', 'line.id')
            ->where('returned.company_id', $company->id)->whereIn('returned.kind', ['supplier_return', BilledSupplierReturns::KIND])->where('returned.status', 'posted')
            ->whereRaw('COALESCE(returned.completed_on, returned.movement_date) <= ?', [$asOf])
            ->groupBy('line.purchase_request_line_id')
            ->selectRaw("line.purchase_request_line_id, SUM(returned.quantity_units) AS units,
                SUM(CASE WHEN returned.kind = 'billed_supplier_return' THEN returned.quantity_units ELSE 0 END) AS billed_units")
            ->when($lock, fn ($query) => $query->sharedLock())->get()->keyBy('purchase_request_line_id');
        $billed = DB::table('purchase_bill_match_lines as line')->join('purchase_bill_matches as matched', 'matched.id', '=', 'line.purchase_bill_match_id')
            ->join('purchase_receipt_lines as receipt', 'receipt.id', '=', 'line.purchase_receipt_line_id')
            ->join('purchase_receipts as receipt_header', 'receipt_header.id', '=', 'receipt.purchase_receipt_id')
            ->join('purchase_orders as po', 'po.id', '=', 'receipt_header.purchase_order_id')
            ->join('purchase_requests as pr', 'pr.id', '=', 'po.purchase_request_id')
            ->join('business_documents as bill', 'bill.id', '=', 'matched.business_document_id')
            ->where('matched.company_id', $company->id)->where('receipt_header.company_id', $company->id)
            ->where('po.company_id', $company->id)->where('pr.company_id', $company->id)
            ->where('bill.company_id', $company->id)->where($purchaseScope)
            ->whereNotNull('matched.active_invoice_key')->whereIn('bill.status', ['posted', 'paid'])->where('bill.issue_date', '<=', $asOf)
            ->groupBy('receipt.purchase_request_line_id')->selectRaw('receipt.purchase_request_line_id, SUM(line.quantity_units) AS units')
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('units', 'purchase_request_line_id');

        $reserved = $open = 0;
        $release = $pending = [];
        foreach ($approved as $request) {
            $order = $request->order;
            if (! $order || $order->issued_on->toDateString() > $asOf) {
                if ($request->replaces_order_id) {
                    $pending[$request->id] = [$request->replaces_order_id, $this->requestValue($request)];
                } else {
                    $reserved = SupportedMinor::sum([$reserved, $this->requestValue($request)]);
                }

                continue;
            }
            $closed = $order->closed_at && $order->closed_at->lte($end);
            $orderAmounts = $request->lines->map(function ($line) use ($closed, $received, $billed, $corrected, $supplierReturns) {
                $returned = $supplierReturns->get($line->id);
                $delivered = SupportedMinor::sum([$received[$line->id] ?? 0, -($corrected[$line->id] ?? 0), -($returned->units ?? 0)]);
                $billedUnits = SupportedMinor::difference($billed[$line->id] ?? 0, $returned->billed_units ?? 0);
                $activeUnits = max(0, SupportedMinor::difference($closed ? $delivered : $line->quantity_units, $billedUnits));
                $retainedUnits = max(0, SupportedMinor::difference($delivered, $billedUnits));

                return [Money::multiply($line->unit_price_minor, Money::toDecimal($activeUnits, 4)),
                    Money::multiply($line->unit_price_minor, Money::toDecimal($retainedUnits, 4))];
            })->all();
            $active = Money::baseAmount(SupportedMinor::sum(array_column($orderAmounts, 0)), $request->exchange_rate);
            $retained = Money::baseAmount(SupportedMinor::sum(array_column($orderAmounts, 1)), $request->exchange_rate);
            $open = SupportedMinor::sum([$open, $active]);
            $release[$order->id] = max(0, SupportedMinor::difference($active, $retained));
        }

        $holds = [];
        foreach ($pending as $id => [$orderId, $amount]) {
            $holds[$id] = max(0, SupportedMinor::difference($amount, $release[$orderId] ?? 0));
        }
        $result = ['reserved_minor' => SupportedMinor::sum([$reserved, ...array_values($holds)]), 'open_order_minor' => $open];
        if ($replacement?->replaces_order_id) {
            $result['replacement_adjustment_minor'] = SupportedMinor::sum([
                $this->requestValue($replacement, $accountIds), -($release[$replacement->replaces_order_id] ?? 0), -($holds[$replacement->id] ?? 0),
            ]);
        }

        return $result;
    }
}

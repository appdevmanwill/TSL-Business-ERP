<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\FinancialDimensions;
use App\Services\Money;
use App\Services\ProcurementBillMatcher;
use DomainException;

final class PurchaseMatchHistoryValidator
{
    public const ENTITIES = ['purchase_bill_matches', 'purchase_bill_match_lines', 'purchase_bill_match_orders', 'purchase_orders',
        'purchase_requests', 'purchase_request_lines', 'purchase_receipts', 'purchase_receipt_lines', 'business_documents', 'business_document_lines',
        'inventory_operations', 'inventory_valuations', 'inventory_bill_allocations', 'accounts', 'journal_entries', 'journal_lines'];

    public function check(array $history): array
    {
        $allocations = [];
        foreach ($history['purchase_bill_match_orders'] ?? [] as $allocation) {
            $match = $allocation['purchase_bill_match_id'];
            $order = $allocation['purchase_order_id'];
            if (isset($allocations[$match][$order])) {
                $this->invalid();
            }
            $allocations[$match][$order] = $allocation;
        }
        $claims = [];
        foreach ($history['purchase_bill_match_lines'] ?? [] as $line) {
            $source = $history['purchase_receipt_lines'][$line['purchase_receipt_line_id']] ?? [];
            $order = $history['purchase_receipts'][$source['purchase_receipt_id'] ?? '']['purchase_order_id'] ?? null;
            if (! $order || ! isset($source['purchase_request_line_id'])) {
                $this->invalid();
            }
            $claimed = &$claims[$line['purchase_bill_match_id']][$source['purchase_request_line_id']];
            if ($claimed !== null && $claimed['order'] !== $order) {
                $this->invalid();
            }
            $claimed = ['order' => $order, 'units' => SupportedMinor::sum([$claimed['units'] ?? 0, $line['quantity_units'] ?? 0])];
            unset($claimed);
        }
        $billLines = [];
        foreach ($history['business_document_lines'] ?? [] as $line) {
            $billLines[$line['business_document_id']][$line['ref']] = $line;
        }
        $basis = [];
        $selectedSources = $legacyCredits = [];
        foreach ($history['business_documents'] ?? [] as $ref => $document) {
            if ($document['type'] !== 'purchase_credit' || isset($document['inventory_supplier_return_id'])
                || ! isset($document['source_document_id'])) {
                continue;
            }
            $source = $document['source_document_id'];
            if (array_column($billLines[$ref] ?? [], 'source_line_id') !== []) {
                $selectedSources[$source] = true;
            } elseif ($document['status'] === 'posted') {
                $legacyCredits[$source] = true;
            }
        }
        foreach ($history['purchase_bill_matches'] ?? [] as $ref => $match) {
            $claimed = $claims[$ref] ?? [];
            $ordersByLine = array_column($claimed, 'order');
            $orders = $allocations[$ref] ?? [];
            if ($orders === []) {
                if (count(array_unique($ordersByLine)) > 1) {
                    $this->invalid();
                }

                continue;
            }
            $billRef = $match['business_document_id'];
            $bill = $history['business_documents'][$billRef] ?? [];
            $lines = $billLines[$billRef] ?? [];
            if (count($orders) < 2 || ! isset($orders[$match['purchase_order_id']]) || $ordersByLine === []
                || array_diff(array_unique($ordersByLine), array_keys($orders)) || count($lines) !== count($ordersByLine)
                || ! isset($bill['type'], $bill['subtotal_minor'], $bill['tax_minor'], $bill['exchange_rate'])
                || $bill['type'] !== 'bill' || $bill['subtotal_minor'] <= 0
                || ($bill['contact_id'] ?? null) !== $match['supplier_id'] || $bill['total_minor'] !== $match['gross_minor']
                || Money::baseAmount($bill['total_minor'], $bill['exchange_rate']) !== $match['base_gross_minor']) {
                $this->invalid();
            }
            uksort($lines, 'strnatcmp');
            uksort($claimed, 'strnatcmp');
            $invoiceLines = array_values($lines);
            foreach (array_keys($claimed) as $index => $requestLineRef) {
                $claim = $claimed[$requestLineRef];
                $invoiceLine = $invoiceLines[$index];
                $requestLine = $history['purchase_request_lines'][$requestLineRef] ?? [];
                if (! isset($requestLine['purchase_request_id'], $invoiceLine['quantity'], $invoiceLine['unit_price_minor'])
                    || $requestLine['purchase_request_id'] !== ($history['purchase_orders'][$claim['order']]['purchase_request_id'] ?? null)
                    || $claim['units'] <= 0 || $claim['units'] !== Money::fromDecimal($invoiceLine['quantity'], 4)
                    || $invoiceLine['unit_price_minor'] !== ($requestLine['unit_price_minor'] ?? null)) {
                    $this->invalid();
                }
            }
            $expected = ProcurementBillMatcher::orderAmounts($bill, $invoiceLines, array_column($claimed, 'order'));
            foreach ($orders as $order => $allocation) {
                $request = $history['purchase_orders'][$order]['purchase_request_id'] ?? '';
                $terms = $history['purchase_requests'][$request] ?? [];
                if (! isset($expected[$order]) || ($terms['supplier_id'] ?? null) !== $match['supplier_id']
                    || ($terms['currency'] ?? null) !== ($bill['currency'] ?? null) || ($terms['status'] ?? null) !== 'approved') {
                    $this->invalid();
                }
                foreach (['project_id', ...FinancialDimensions::FIELDS, ...array_keys($expected[$order])] as $field) {
                    if (($allocation[$field] ?? null) !== ($expected[$order][$field] ?? $terms[$field] ?? null)) {
                        $this->invalid();
                    }
                }
            }
            if (isset($selectedSources[$billRef])) {
                if (isset($legacyCredits[$billRef])) {
                    $this->invalidJournal();
                }
                $basis += $this->creditBasis($history, $bill, $invoiceLines, $claimed, $orders);
            }
        }
        $this->checkJournalAllocations($history, $allocations, $basis, $billLines);

        return $basis;
    }

    private function creditBasis(array $history, array $bill, array $lines, array $claimed, array $orders): array
    {
        $journal = null;
        foreach ($history['journal_entries'] ?? [] as $entry) {
            if (($entry['source_id'] ?? null) === $bill['ref'] && $entry['status'] === 'posted') {
                if ($journal !== null) {
                    $this->invalidJournal();
                }
                $journal = $entry['ref'];
            }
        }
        $taxControls = [];
        $bookedTax = 0;
        foreach ($history['journal_lines'] ?? [] as $line) {
            $account = $history['accounts'][$line['account_id']] ?? [];
            if ($line['journal_entry_id'] === $journal && ($line['memo'] ?? null) === 'Input VAT'
                && ($account['type'] ?? null) === 'asset' && ($account['subtype'] ?? null) === 'tax') {
                $taxControls[$line['account_id']] = true;
                $bookedTax = SupportedMinor::sum([$bookedTax, $line['debit_minor'], -$line['credit_minor']]);
            }
        }
        $amounts = ProcurementBillMatcher::lineAmounts($bill, $lines);
        if (! $journal || $bookedTax !== SupportedMinor::sum(array_column($amounts, 'base_tax_minor'))
            || ($bookedTax > 0 && count($taxControls) !== 1)) {
            $this->invalidJournal();
        }
        $stock = [];
        foreach ($history['inventory_bill_allocations'] ?? [] as $record) {
            if ($record['business_document_id'] !== $bill['ref']) {
                continue;
            }
            $valuation = $history['inventory_valuations'][$record['inventory_valuation_id']] ?? [];
            $movement = $history['inventory_operations'][$valuation['inventory_operation_id'] ?? ''] ?? [];
            $receiptLine = $history['purchase_receipt_lines'][$movement['purchase_receipt_line_id'] ?? ''] ?? [];
            if (! isset($receiptLine['purchase_request_line_id'])) {
                $this->invalidJournal();
            }
            $stock[$receiptLine['purchase_request_line_id']] = true;
        }
        $basis = [];
        foreach (array_keys($claimed) as $index => $requestLine) {
            $line = $lines[$index];
            $amount = $amounts[$index];
            $basis[$line['ref']] = ['allocation' => $orders[$claimed[$requestLine]['order']]['ref'], 'requires_stock_return' => isset($stock[$requestLine]),
                'posting' => ['detail_account_id' => $line['account_id'], 'account_id' => array_key_first($taxControls),
                    'base_subtotal_minor' => $amount['base_gross_minor'] - $amount['base_tax_minor'], 'base_tax_minor' => $amount['base_tax_minor']]];
        }

        return $basis;
    }

    private function checkJournalAllocations(array $history, array $allocations, array $basis, array $billLines): void
    {
        $scopeFields = ['project_id', ...FinancialDimensions::FIELDS];
        $posted = $ordinary = $postedOrdinary = [];
        foreach ($billLines as $ref => $creditLines) {
            $document = $history['business_documents'][$ref] ?? [];
            if (($document['type'] ?? null) !== 'purchase_credit' || ($document['status'] ?? null) !== 'posted'
                || isset($document['inventory_supplier_return_id'])) {
                continue;
            }
            foreach ($creditLines as $line) {
                $source = $basis[$line['source_line_id'] ?? ''] ?? null;
                if (! $source) {
                    continue;
                }
                $ordinary[$ref] ??= [];
                $scope = $source['allocation'];
                $posting = $line['metadata']['vat_posting'] ?? [];
                foreach (['detail_account_id' => 'base_subtotal_minor', 'account_id' => 'base_tax_minor'] as $accountKey => $amountKey) {
                    if (($posting[$amountKey] ?? 0) > 0 && isset($posting[$accountKey])) {
                        $account = $posting[$accountKey];
                        $ordinary[$ref][$scope][$account] = SupportedMinor::sum([$ordinary[$ref][$scope][$account] ?? 0, $posting[$amountKey]]);
                    }
                }
            }
        }
        foreach ($history['journal_lines'] ?? [] as $line) {
            if (! isset($line['purchase_bill_match_order_id'])) {
                continue;
            }
            $scope = $history['purchase_bill_match_orders'][$line['purchase_bill_match_order_id']] ?? [];
            $journal = $history['journal_entries'][$line['journal_entry_id']] ?? [];
            $source = $journal['source_id'] ?? '';
            $document = $history['business_documents'][$source] ?? [];
            $match = $history['purchase_bill_matches'][$scope['purchase_bill_match_id'] ?? ''] ?? [];
            if (! $scope || ($journal['status'] ?? null) !== 'posted' || ! isset($match['business_document_id'], $document['type'])) {
                $this->invalidJournal();
            }
            foreach (FinancialDimensions::FIELDS as $field) {
                if (($line[$field] ?? null) !== ($scope[$field] ?? null)) {
                    $this->invalidJournal();
                }
            }
            if ($document['type'] === 'bill' && $match['business_document_id'] === $source) {
                $order = $scope['purchase_order_id'];
                $posted[$source][$order] = SupportedMinor::sum([$posted[$source][$order] ?? 0, $line['debit_minor'], -$line['credit_minor']]);

                continue;
            }
            if (isset($ordinary[$source]) && ($document['source_document_id'] ?? null) === $match['business_document_id']) {
                $account = $line['account_id'];
                if ($line['debit_minor'] !== 0 || ! isset($ordinary[$source][$scope['ref']][$account])) {
                    $this->invalidJournal();
                }
                $postedOrdinary[$source][$scope['ref']][$account] = SupportedMinor::sum([
                    $postedOrdinary[$source][$scope['ref']][$account] ?? 0, $line['credit_minor'],
                ]);

                continue;
            }
            $return = $history['inventory_operations'][$document['inventory_supplier_return_id'] ?? ''] ?? [];
            $delivered = $history['purchase_receipt_lines'][$return['purchase_receipt_line_id'] ?? ''] ?? [];
            $receipt = $history['purchase_receipts'][$delivered['purchase_receipt_id'] ?? ''] ?? [];
            if ($document['type'] !== 'purchase_credit' || ($document['source_document_id'] ?? null) !== $match['business_document_id']
                || ($return['kind'] ?? null) !== 'billed_supplier_return' || ($return['status'] ?? null) !== 'posted'
                || ($receipt['purchase_order_id'] ?? null) !== $scope['purchase_order_id']) {
                $this->invalidJournal();
            }
            foreach ($scopeFields as $field) {
                if (($document[$field] ?? null) !== ($scope[$field] ?? null)) {
                    $this->invalidJournal();
                }
            }
        }
        foreach ($ordinary as $document => $amounts) {
            if (($postedOrdinary[$document] ?? []) != $amounts) {
                $this->invalidJournal();
            }
        }
        foreach ($allocations as $matchRef => $orders) {
            $billRef = $history['purchase_bill_matches'][$matchRef]['business_document_id'] ?? '';
            $bill = $history['business_documents'][$billRef] ?? [];
            if (! in_array($bill['status'] ?? null, ['posted', 'paid'], true)) {
                continue;
            }
            foreach ($orders as $order => $scope) {
                if (isset($posted[$billRef])) {
                    if (($posted[$billRef][$order] ?? null) !== $scope['base_gross_minor']) {
                        $this->invalidJournal();
                    }
                } else {
                    foreach ($scopeFields as $field) {
                        if (($bill[$field] ?? null) !== ($scope[$field] ?? null)) {
                            $this->invalidJournal();
                        }
                    }
                }
            }
        }
    }

    private function invalidJournal(): never
    {
        throw new DomainException('Attributed journal lines do not reconcile to the recorded supplier bill order allocations.');
    }

    private function invalid(): never
    {
        throw new DomainException('Multi-order bill allocations do not reconcile to the supplier invoice and approved receipt orders.');
    }
}

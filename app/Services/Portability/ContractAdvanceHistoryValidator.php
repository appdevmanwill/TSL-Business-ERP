<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\ContractAdvances;
use DomainException;

final class ContractAdvanceHistoryValidator
{
    public function check(array $data, array $contracts, array $movements, array $journals, string $currency): array
    {
        $reviews = $data['contract_advance_reviews'] ?? [];
        $payments = $data['payments'] ?? [];
        $documents = $data['business_documents'] ?? [];
        $accounts = array_column($data['accounts'] ?? [], 'ref', 'code');
        $advanceMovements = $invoices = [];
        foreach ($movements as $contract => $rows) {
            foreach ($rows as $row) {
                if ($row['kind'] === 'advance') {
                    if (isset($advanceMovements[$row['advance_review_id']])) {
                        $this->fail();
                    }
                    $advanceMovements[$row['advance_review_id']] = $row;
                }
                if ($row['kind'] === 'invoice' && $row['status'] === 'posted') {
                    $invoices[$row['business_document_id']] = $contract;
                }
            }
        }
        $paymentEntries = [];
        foreach ($data['journal_entries'] ?? [] as $row) {
            if (($row['source_type'] ?? '') === 'payment' && $row['status'] === 'posted') {
                $paymentEntries[$row['source_id']] = $row;
            }
        }
        $lines = [];
        foreach ($data['journal_lines'] ?? [] as $line) {
            $lines[$line['journal_entry_id']][] = [$line['account_id'], $line['debit_minor'], $line['credit_minor']];
        }
        $receiptUsage = $postedUsageByDate = $claimed = $applied = [];
        foreach ($reviews as $ref => $row) {
            $agreement = $contracts[$row['service_contract_id'] ?? ''] ?? [];
            $payment = $payments[$row['payment_id'] ?? ''] ?? [];
            $kind = $row['kind'] ?? '';
            $status = $row['status'] ?? '';
            $date = $row['posting_on'] ?? '';
            $minor = $row['amount_minor'] ?? 0;
            $parent = $reviews[$row['parent_id'] ?? ''] ?? [];
            $beforeBilling = (bool) ($row['before_billing'] ?? false);
            $invoice = $documents[$row['invoice_id'] ?? ''] ?? [];
            if (! $agreement || ! $payment || ! isset(ContractAdvances::KINDS[$kind], $row['prepared_by']) || $minor <= 0
                || ! in_array($status, ['pending', 'reserved', 'declined', 'cancelled', 'posted'], true)
                || (in_array($status, ['reserved', 'cancelled'], true) && ! $beforeBilling) || ($beforeBilling && $kind !== 'apply')
                || ($status !== 'pending') !== isset($row['reviewed_by'], $row['reviewed_at']) || $row['prepared_by'] === ($row['reviewed_by'] ?? null)
                || ($status === 'posted') !== isset($row['journal_entry_id']) || $date < $agreement['agreed_on']
                || $payment['status'] !== 'posted' || $payment['direction'] !== 'receipt' || $payment['currency'] !== $currency
                || ($payment['contact_id'] ?? null) !== $agreement['customer_id'] || $date < $payment['payment_date']
                || in_array($kind, ['apply', 'release', 'reverse'], true) !== ($parent !== []) || in_array($kind, ['apply', 'settle', 'reverse'], true) !== ($invoice !== [])) {
                $this->fail();
            }
            $receiptJournal = $paymentEntries[$row['payment_id']] ?? [];
            $deposit = $accounts['2200'] ?? null;
            $original = array_filter($lines[$receiptJournal['ref'] ?? ''] ?? [], fn ($line) => $line[0] === $deposit);
            if (! $deposit || ($payment['unallocated_minor'] ?? 0) <= 0 || $receiptJournal === [] || $receiptJournal['entry_date'] !== $payment['payment_date']
                || array_values($original) !== [[$deposit, 0, $payment['unallocated_minor']]]) {
                $this->fail();
            }
            if ($parent) {
                if ($parent['service_contract_id'] !== $row['service_contract_id'] || $parent['payment_id'] !== $row['payment_id']
                    || $parent['status'] !== 'posted' || $date < $parent['posting_on']
                    || ($kind === 'reverse' ? (! in_array($parent['kind'], ['apply', 'settle'], true) || $parent['invoice_id'] !== $row['invoice_id']) : $parent['kind'] !== 'assign')) {
                    $this->fail();
                }
                if (in_array($status, ['reserved', 'pending', 'posted'], true)) {
                    $claimed[$parent['ref']] = SupportedMinor::sum([$claimed[$parent['ref']] ?? 0, $minor]);
                    if ($claimed[$parent['ref']] > $parent['amount_minor']) {
                        $this->fail();
                    }
                }
            }
            if (in_array($kind, ['assign', 'settle'], true) && in_array($status, ['pending', 'posted'], true)) {
                $receiptUsage[$payment['ref']][] = $minor;
            }
            if (in_array($kind, ['release', 'reverse'], true) && $status === 'posted') {
                $receiptUsage[$payment['ref']][] = -$minor;
            }
            if ($status !== 'posted') {
                continue;
            }
            $depositChange = match ($kind) {
                'assign', 'settle' => $minor,
                'release', 'reverse' => -$minor,
                default => 0,
            };
            $postedUsageByDate[$payment['ref']][$date][] = $depositChange;
            if ($invoice) {
                if (($invoices[$invoice['ref']] ?? null) !== $row['service_contract_id'] || $invoice['type'] !== 'invoice'
                    || ! in_array($invoice['status'], ['posted', 'paid'], true) || $invoice['currency'] !== $currency
                    || ($invoice['contact_id'] ?? null) !== $agreement['customer_id'] || $date < $invoice['issue_date']
                    || ($beforeBilling && $date !== $invoice['issue_date'])) {
                    $this->fail();
                }
                $applied[$invoice['ref']][] = $kind === 'reverse' ? -$minor : $minor;
            }
            $movement = $advanceMovements[$ref] ?? [];
            $delta = match ($kind) {
                'assign' => $minor,
                'apply', 'release' => -$minor,
                default => 0,
            };
            $journal = $journals[$row['journal_entry_id']] ?? [];
            $source = 'source:'.hash('sha256', ContractAdvances::SOURCE.'|'.substr($ref, strlen('contract_advance_reviews:')));
            if (($journal['source_id'] ?? null) !== $source || ($journal['status'] ?? null) !== 'posted' || ($journal['entry_date'] ?? null) !== $date
                || ($delta !== 0) !== ($movement !== []) || ($movement && ($movement['service_contract_id'] !== $row['service_contract_id']
                    || $movement['status'] !== 'posted' || $movement['journal_entry_id'] !== $row['journal_entry_id']
                    || $movement['posting_on'] !== $date || $movement['amount_minor'] !== $delta))) {
                $this->fail();
            }
            $policy = $data['contract_accounting_policies'][$agreement['policy_id'] ?? ''] ?? [];
            if (! $policy) {
                $this->fail();
            }
            $expected = [];
            $asset = $movement['asset_delta_minor'] ?? 0;
            $liability = $movement['liability_delta_minor'] ?? 0;
            if ($asset !== 0) {
                $expected[] = [$policy['asset_account_id'], max(0, $asset), max(0, -$asset)];
            }
            if ($liability !== 0) {
                $expected[] = [$policy['liability_account_id'], max(0, -$liability), max(0, $liability)];
            }
            if ($kind !== 'apply') {
                $debit = in_array($kind, ['assign', 'settle'], true);
                $expected[] = [$deposit, $debit ? $minor : 0, $debit ? 0 : $minor];
            }
            if ($invoice) {
                $expected[] = [$accounts['1100'] ?? null, $kind === 'reverse' ? $minor : 0, $kind === 'reverse' ? 0 : $minor];
            }
            $actual = $lines[$journal['ref']] ?? [];
            sort($actual);
            sort($expected);
            if ($actual !== $expected) {
                $this->fail();
            }
            unset($journals[$journal['ref']], $advanceMovements[$ref]);
        }
        foreach ($receiptUsage as $id => $amounts) {
            $used = SupportedMinor::sum($amounts);
            if ($used < 0 || $used > $payments[$id]['unallocated_minor']) {
                $this->fail();
            }
        }
        foreach ($postedUsageByDate as $id => $dailyChanges) {
            ksort($dailyChanges);
            $used = 0;
            foreach ($dailyChanges as $amounts) {
                $used = SupportedMinor::sum([$used, ...$amounts]);
                if ($used < 0 || $used > $payments[$id]['unallocated_minor']) {
                    $this->fail();
                }
            }
        }
        if ($journals || $advanceMovements) {
            $this->fail();
        }

        return array_map(SupportedMinor::sum(...), $applied);
    }

    private function fail(): never
    {
        throw new DomainException('Customer advance history does not reconcile to the receipt, invoice and posted journals.');
    }
}

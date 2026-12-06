<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\AnnualFinancialBudget;
use App\Services\ContractFulfilment;
use App\Services\FinancialDimensions;
use DomainException;

final class ContractFulfilmentHistoryValidator
{
    private const PLAN = ['transferred_bps', 'before_minor', 'carrying_minor', 'unimpaired_minor'];

    public function check(array $data, array $contracts, array $obligations, array $postedJournals, array $linesByJournal): void
    {
        $reviews = $data['contract_fulfilment_reviews'] ?? [];
        $lines = $data['journal_lines'] ?? [];
        $accounts = $data['accounts'] ?? [];
        $claims = $latest = $anchors = $pending = [];
        $obligationContracts = [];
        foreach ($obligations as $contract => $items) {
            foreach ($items as $item) {
                $obligationContracts[$item['ref']] = $contract;
            }
        }
        $labour = array_column($data['labour_project_costs'] ?? [], 'project_id', 'journal_line_id');
        uksort($reviews, 'strnatcmp');
        foreach ($reviews as $ref => $row) {
            $contract = $contracts[$row['service_contract_id'] ?? ''] ?? [];
            $status = $row['status'] ?? null;
            $kind = $row['kind'] ?? '';
            $cost = $row['input_minor'] ?? null;
            $parent = $row['capitalisation_id'] ?? null;
            $source = $lines[$row['source_line_id'] ?? ''] ?? [];
            $journal = $data['journal_entries'][$source['journal_entry_id'] ?? ''] ?? [];
            $account = $data['contract_accounting_policies'][$contract['policy_id'] ?? '']['fulfilment_account_id'] ?? '';
            if (! $contract || ($contract['status'] ?? null) !== 'active' || ! isset($row['prepared_by'])
                || ! in_array($status, ['pending', 'posted', 'declined'], true) || ! isset(ContractFulfilment::KINDS[$kind])
                || ($status !== 'pending') !== isset($row['reviewed_by'], $row['reviewed_at']) || $row['prepared_by'] === ($row['reviewed_by'] ?? null)
                || ($obligationContracts[$row['contract_obligation_id'] ?? ''] ?? null) !== $row['service_contract_id']
                || ($accounts[$account]['subtype'] ?? null) !== ContractFulfilment::ACCOUNT || ($accounts[$account]['type'] ?? null) !== 'asset'
                || ! $source || $source['debit_minor'] <= 0 || $source['credit_minor'] !== 0
                || ! in_array($accounts[$source['account_id']]['type'] ?? null, AnnualFinancialBudget::EXPENSES, true)
                || ($journal['status'] ?? null) !== 'posted' || isset($journal['reverses_entry_id']) || $row['posting_on'] < max($journal['entry_date'], $contract['agreed_on'])
                || $this->project($data, $journal, $source, $labour) !== $contract['project_id']) {
                $this->fail();
            }

            if ($kind === 'capitalise') {
                $used = SupportedMinor::sum([$claims[$source['ref']] ?? 0, $cost ?? 0]);
                if ($parent !== null || $cost <= 0 || ($status !== 'declined' && $used > $source['debit_minor'])) {
                    $this->fail();
                }
                $plan = ['before_minor' => 0, 'transferred_bps' => 0, 'carrying_minor' => $cost, 'unimpaired_minor' => $cost];
                if ($status !== 'declined') {
                    $claims[$source['ref']] = $used;
                }
                if ($status === 'posted') {
                    $latest[$ref] = $anchors[$ref] = $row;
                }
            } else {
                $asset = $reviews[$parent] ?? [];
                $prior = $latest[$parent] ?? [];
                if (! $prior || isset($pending[$parent]) || $prior['transferred_bps'] >= 10000 || $prior['kind'] === 'write_off' || $row['posting_on'] < $prior['posting_on']
                    || $asset['source_line_id'] !== $source['ref'] || $asset['contract_obligation_id'] !== $row['contract_obligation_id']
                    || $asset['service_contract_id'] !== $row['service_contract_id'] || ($kind === 'recoverability') !== isset($cost)) {
                    $this->fail();
                }
                $plan = ContractFulfilment::transition($kind, $prior, $asset['input_minor'], $anchors[$parent], $cost, $row['transferred_bps']);
                if ($status === 'posted') {
                    $latest[$parent] = $row;
                    if ($kind === 'recoverability') {
                        $anchors[$parent] = $row;
                    }
                }
                if ($status === 'pending') {
                    $pending[$parent] = true;
                }
            }
            foreach (self::PLAN as $field) {
                if (($row[$field] ?? null) !== $plan[$field]) {
                    $this->fail();
                }
            }
            $delta = SupportedMinor::difference($row['carrying_minor'], $row['before_minor']);
            if (($status === 'posted' && $delta !== 0) !== isset($row['journal_entry_id'])) {
                $this->fail();
            }
            if (isset($row['journal_entry_id'])) {
                $entry = $postedJournals[$row['journal_entry_id']] ?? [];
                $sourceRef = 'source:'.hash('sha256', ContractFulfilment::SOURCE.'|'.substr($ref, strlen('contract_fulfilment_reviews:')));
                if (($entry['source_id'] ?? null) !== $sourceRef || ($entry['entry_date'] ?? null) !== $row['posting_on'] || ($entry['status'] ?? null) !== 'posted') {
                    $this->fail();
                }
                $dims = array_map(fn ($field) => $source[$field] ?? null, FinancialDimensions::FIELDS);
                $expected = [[$account, max(0, $delta), max(0, -$delta), ...$dims],
                    [$source['account_id'], max(0, -$delta), max(0, $delta), ...$dims]];
                $actual = array_map(fn ($id) => [$lines[$id]['account_id'], $lines[$id]['debit_minor'], $lines[$id]['credit_minor'],
                    ...array_map(fn ($field) => $lines[$id][$field] ?? null, FinancialDimensions::FIELDS)], $linesByJournal[$entry['ref']] ?? []);
                sort($actual);
                sort($expected);
                if ($expected !== $actual) {
                    $this->fail();
                }
                unset($postedJournals[$entry['ref']]);
            }
        }
        if ($postedJournals !== []) {
            $this->fail();
        }
    }

    private function project(array $data, array $journal, array $line, array $labour): ?string
    {
        $source = $journal['source_id'] ?? '';
        $matched = $line['purchase_bill_match_order_id'] ?? '';

        return match ($journal['source_type'] ?? null) {
            'labour_allocation' => $labour[$line['ref']] ?? null,
            'quick_transaction' => $data['quick_transactions'][$source]['project_id'] ?? null,
            'staff_expense' => $data['staff_expenses'][$source]['project_id'] ?? null,
            'business_document' => ($data['business_documents'][$source]['type'] ?? null) === 'bill'
                ? ($matched ? ($data['purchase_bill_match_orders'][$matched]['project_id'] ?? null) : ($data['business_documents'][$source]['project_id'] ?? null)) : null,
            default => null,
        };
    }

    private function fail(): never
    {
        throw new DomainException('Contract fulfilment cost evidence does not reconcile to the posted source and cost movements.');
    }
}

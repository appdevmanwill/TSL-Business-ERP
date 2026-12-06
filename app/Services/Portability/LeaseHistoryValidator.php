<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\LeaseAccounting;
use App\Services\LeaseSchedule;
use Carbon\CarbonImmutable;
use DomainException;

/** Reconciles recorded lease terms, balances and journal evidence in a company archive. */
final class LeaseHistoryValidator
{
    public const ENTITIES = ['company_leases', 'lease_periods', 'lease_initial_costs', 'lease_accruals',
        'lease_payments', 'lease_payment_allocations', 'journal_entries', 'journal_lines'];

    public function check(array $records): void
    {
        $periods = $this->group($records['lease_periods'] ?? [], 'company_lease_id');
        $costs = $this->group($records['lease_initial_costs'] ?? [], 'company_lease_id');
        $accruals = $this->group($records['lease_accruals'] ?? [], 'company_lease_id');
        $payments = $this->group($records['lease_payments'] ?? [], 'company_lease_id');
        $allocations = $this->group($records['lease_payment_allocations'] ?? [], 'lease_payment_id');
        $entries = $records['journal_entries'] ?? [];
        $lines = $records['journal_lines'] ?? [];
        $linesByJournal = $this->group($lines, 'journal_entry_id');
        $reversed = array_fill_keys(array_filter(array_column($entries, 'reverses_entry_id')), true);
        $claimed = $used = [];
        foreach ($records['company_leases'] as $ref => $lease) {
            $plan = $periods[$ref] ?? [];
            uasort($plan, fn ($a, $b) => $a['due_on'] <=> $b['due_on']);
            $this->checkSchedule($lease, $plan);
            $adjustments = [];
            foreach ($costs[$ref] ?? [] as $cost) {
                $source = $cost['source_line_id'];
                $line = $lines[$source] ?? [];
                $origin = $line['journal_entry_id'] ?? '';
                $active = $lease['status'] === 'active';
                if (($entries[$origin]['status'] ?? null) !== 'posted' || ($entries[$origin]['source_type'] ?? null) !== 'manual_journal'
                    || ($entries[$origin]['entry_date'] ?? null) !== $cost['incurred_on'] || $cost['incurred_on'] > $lease['commences_on']
                    || ($line['account_id'] ?? null) !== ($lease['clearing_account_id'] ?? null)
                    || $cost['amount_minor'] !== $line['debit_minor'] - $line['credit_minor']
                    || isset($adjustments[$source]) || ($active !== isset($cost['claimed_line_id']))
                    || ($active && (isset($claimed[$source]) || isset($reversed[$origin])))) {
                    throw new DomainException('Lease opening evidence does not reconcile to its source journal.');
                }
                $adjustments[$source] = $cost['amount_minor'];
                if ($active) {
                    $claimed[$source] = true;
                }
            }
            $adjustment = SupportedMinor::sum($adjustments);
            if ($adjustment !== $lease['initial_adjustment_minor'] || $lease['rou_cost_minor'] < 0
                || $lease['rou_cost_minor'] !== SupportedMinor::sum([$lease['initial_liability_minor'], $adjustment])) {
                throw new DomainException('Lease opening costs do not reconcile to the schedule and source evidence.');
            }
            $postings = $accruals[$ref] ?? [];
            $settlements = $payments[$ref] ?? [];
            if ($lease['status'] === 'active') {
                $opening = [[$lease['rou_account_id'], $lease['rou_cost_minor']], [$lease['liability_account_id'], -$lease['initial_liability_minor']],
                    [$lease['clearing_account_id'] ?? null, -$adjustment]];
                $this->checkJournal($lease['recognition_journal_id'], LeaseAccounting::RECOGNITION, $ref, $lease['commences_on'],
                    $opening, $entries, $linesByJournal, $used);
            } elseif ($postings !== [] || $settlements !== []) {
                throw new DomainException('A lease without recognition contains accruals or settlements.');
            }
            $this->checkAccruals($lease, $plan, $postings, $entries, $linesByJournal, $used);
            $this->checkPayments($lease, $plan, $settlements, $allocations, $entries, $linesByJournal, $used);
        }
        foreach ($entries as $ref => $entry) {
            if (in_array($entry['source_type'] ?? null, [LeaseAccounting::RECOGNITION, LeaseAccounting::ACCRUAL, LeaseAccounting::PAYMENT], true)
                && (! isset($used[$ref]) || isset($reversed[$ref]))) {
                throw new DomainException('A lease journal is missing its supported source record or has been reversed.');
            }
        }
    }

    private function group(array $rows, string $key): array
    {
        $groups = [];
        foreach ($rows as $ref => $row) {
            $groups[$row[$key]][$ref] = $row;
        }

        return $groups;
    }

    private function checkSchedule(array $lease, array $plan): void
    {
        $dates = array_column($plan, 'payment_minor', 'due_on');
        $starts = $lease['commences_on'];
        if ($dates === [] || count($dates) !== count($plan) || count($dates) > 360
            || $lease['expires_on'] > CarbonImmutable::parse($starts)->addYearsNoOverflow(30)->toDateString()
            || array_key_first($dates) <= $starts || array_key_last($dates) > $lease['expires_on']) {
            throw new DomainException('Lease instalment dates do not reconcile to the recorded term.');
        }
        $expected = LeaseSchedule::build($starts, (string) $lease['discount_percent'], $dates);
        if ($lease['initial_liability_minor'] <= 0 || $lease['initial_liability_minor'] !== $expected['initial_liability_minor']) {
            throw new DomainException('The opening lease liability does not reconcile to the instalment schedule.');
        }
        foreach (array_values($plan) as $index => $period) {
            if (array_diff_assoc($expected['periods'][$index], $period) !== []) {
                throw new DomainException('Lease instalment amounts do not reconcile to the recorded schedule.');
            }
        }
    }

    private function checkAccruals(array $lease, array $plan, array $postings, array $entries, array $lines, array &$used): void
    {
        usort($postings, fn ($a, $b) => $a['posting_on'] <=> $b['posting_on']);
        $interest = $depreciation = 0;
        $last = null;
        $starts = $lease['commences_on'];
        foreach ($postings as $posting) {
            $date = $posting['posting_on'];
            $nextInterest = LeaseSchedule::interestThrough($starts, (string) $lease['discount_percent'], $plan, $date);
            $nextDepreciation = LeaseSchedule::depreciationThrough($lease['rou_cost_minor'], $starts, $lease['expires_on'], $date);
            if ($date < $starts || $date === $last || $posting['interest_minor'] !== $nextInterest - $interest
                || $posting['depreciation_minor'] !== $nextDepreciation - $depreciation) {
                throw new DomainException('Lease accruals do not reconcile to interest and depreciation through each posting date.');
            }
            $pairs = [[$lease['interest_account_id'], $posting['interest_minor']], [$lease['liability_account_id'], -$posting['interest_minor']],
                [$lease['depreciation_account_id'], $posting['depreciation_minor']], [$lease['contra_account_id'], -$posting['depreciation_minor']]];
            $this->checkJournal($posting['journal_entry_id'], LeaseAccounting::ACCRUAL, $posting['ref'], $date, $pairs, $entries, $lines, $used);
            $last = $date;
            $interest = $nextInterest;
            $depreciation = $nextDepreciation;
        }
        if ($interest !== $lease['accrued_interest_minor'] || $depreciation !== $lease['depreciation_minor']
            || $last !== ($lease['accrued_through'] ?? null)) {
            throw new DomainException('Lease accrual balances do not reconcile to their posted journals.');
        }
    }

    private function checkPayments(array $lease, array $plan, array $payments, array $allocations, array $entries, array $lines, array &$used): void
    {
        $paid = $interestPaid = [];
        $postedPayments = [];
        foreach ($payments as $ref => $payment) {
            $date = $payment['paid_on'];
            $amount = $interest = 0;
            $seen = [];
            $posted = $payment['status'] === 'posted';
            foreach ($allocations[$ref] ?? [] as $allocation) {
                $period = $allocation['lease_period_id'];
                if (! isset($plan[$period]) || isset($seen[$period]) || $plan[$period]['due_on'] > $date
                    || $allocation['amount_minor'] > $plan[$period]['payment_minor']
                    || $allocation['cash_interest_minor'] > $plan[$period]['cash_interest_minor']) {
                    throw new DomainException('A lease settlement refers to an invalid, duplicate or unmatured instalment.');
                }
                $seen[$period] = true;
                $amount = SupportedMinor::sum([$amount, $allocation['amount_minor']]);
                $interest = SupportedMinor::sum([$interest, $allocation['cash_interest_minor']]);
                if ($posted) {
                    $paid[$period] = SupportedMinor::sum([$paid[$period] ?? 0, $allocation['amount_minor']]);
                    $interestPaid[$period] = SupportedMinor::sum([$interestPaid[$period] ?? 0, $allocation['cash_interest_minor']]);
                }
            }
            if ($payment['amount_minor'] !== $amount || $payment['cash_interest_minor'] !== $interest) {
                throw new DomainException('A lease settlement does not reconcile to its instalment allocations.');
            }
            if ($posted) {
                $journal = $payment['journal_entry_id'];
                $pairs = [[$lease['liability_account_id'], $amount], [$payment['cash_account_id'], -$amount]];
                $this->checkJournal($journal, LeaseAccounting::PAYMENT, $ref, $date, $pairs, $entries, $lines, $used);
                $metadata = $entries[$journal]['metadata'] ?? [];
                if (($metadata['lease_cash_interest_minor'] ?? null) !== $interest
                    || ($metadata['lease_interest_cash_class'] ?? null) !== $lease['interest_cash_class']) {
                    throw new DomainException('Paid lease interest does not reconcile to its journal cash-flow classification.');
                }
                $postedPayments[] = $amount;
            }
        }
        foreach ($plan as $ref => $period) {
            $amount = $paid[$ref] ?? 0;
            if ($amount !== $period['paid_minor'] || ($interestPaid[$ref] ?? 0) !== min($amount, $period['cash_interest_minor'])) {
                throw new DomainException('Paid lease instalments do not reconcile to posted allocations.');
            }
        }
        if (SupportedMinor::sum($postedPayments) !== $lease['paid_minor']
            || SupportedMinor::sum([$lease['initial_liability_minor'], $lease['accrued_interest_minor'], -$lease['paid_minor']]) < 0) {
            throw new DomainException('The remaining lease liability does not reconcile to recorded settlements.');
        }
    }

    private function checkJournal(string $ref, string $type, string $source, string $date, array $expected, array $entries, array $lines, array &$used): void
    {
        $entry = $entries[$ref] ?? [];
        $actual = [];
        foreach ($lines[$ref] ?? [] as $line) {
            $account = $line['account_id'];
            if (isset($actual[$account])) {
                throw new DomainException('A lease journal repeats a mapped account.');
            }
            $actual[$account] = $line['debit_minor'] - $line['credit_minor'];
        }
        $amounts = [];
        foreach ($expected as [$account, $amount]) {
            if ($amount !== 0) {
                $amounts[$account] = $amount;
            }
        }
        ksort($actual);
        ksort($amounts);
        if (isset($used[$ref]) || ($entry['status'] ?? null) !== 'posted' || ($entry['source_type'] ?? null) !== $type
            || ($entry['source_id'] ?? null) !== $source || ($entry['entry_date'] ?? null) !== $date || $actual !== $amounts) {
            throw new DomainException('A lease journal does not reconcile to its recorded source, date and amounts.');
        }
        $used[$ref] = true;
    }
}

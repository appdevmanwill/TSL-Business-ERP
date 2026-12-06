<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\CurrentTaxPostings;
use App\Services\Money;
use DomainException;

final class CurrentTaxHistoryValidator
{
    public function check(array $history, string $currency): void
    {
        $actions = $history['current_tax_postings'] ?? [];
        $journals = $history['journal_entries'] ?? [];
        $returns = $history['tax_returns'] ?? [];
        $accounts = $history['accounts'] ?? [];
        $claimed = $corrected = [];
        foreach ($actions as $posting) {
            $return = $returns[$posting['tax_return_id']] ?? [];
            $correction = isset($posting['corrects_id']);
            $total = SupportedMinor::sum([$posting['cit_minor'], $posting['levy_minor'], $posting['top_up_minor']]);
            $journalRef = $posting['journal_entry_id'] ?? null;
            $posted = $posting['status'] === 'posted';
            Money::assertCurrencyRate($currency, 'NGN', $posting['exchange_rate']);
            if ($posting['currency'] !== $currency || ($return['type'] ?? null) !== 'CIT / development levy'
                || $total !== ($return['amount_minor'] ?? null) || $posting['basis_start'] !== ($return['period_start'] ?? null)
                || $posting['basis_end'] !== ($return['period_end'] ?? null)
                || (isset($posting['prepared_by'], $posting['reviewed_by']) && $posting['prepared_by'] === $posting['reviewed_by'])
                || ($journalRef !== null) !== ($posted && $total > 0)) {
                throw new DomainException('Current tax evidence does not reconcile to its calculation or decision.');
            }
            $expected = [];
            $baseTotal = 0;
            foreach (array_keys(CurrentTaxPostings::COMPONENTS) as $kind) {
                $native = $posting[$kind.'_minor'];
                $base = $posting[$kind.'_base_minor'];
                if ($native < 0 || $base !== Money::baseAmount($native, $posting['exchange_rate']) || ($native > 0 && $base <= 0)) {
                    throw new DomainException('A current tax component does not reconcile to its functional conversion.');
                }
                if ($base > 0) {
                    $account = $this->account($kind, $posting, $accounts);
                    $expected[$account] = $correction ? $base : -$base;
                    $baseTotal = SupportedMinor::sum([$baseTotal, $base]);
                }
            }
            if ($baseTotal > 0) {
                $expected[$this->account('expense', $posting, $accounts)] = $correction ? -$baseTotal : $baseTotal;
            }
            $original = $correction ? ($actions[$posting['corrects_id']] ?? []) : [];
            if ($correction) {
                $fields = ['tax_return_id', 'basis_start', 'basis_end', 'exchange_rate', 'cit_minor', 'levy_minor', 'top_up_minor',
                    'cit_base_minor', 'levy_base_minor', 'top_up_base_minor', 'expense_account_id', 'cit_account_id', 'levy_account_id', 'top_up_account_id'];
                foreach ($fields as $field) {
                    if (($posting[$field] ?? null) !== ($original[$field] ?? null)) {
                        throw new DomainException('A current tax correction differs from its original provision.');
                    }
                }
                if (($original['status'] ?? null) !== 'posted' || isset($original['corrects_id'])
                    || $posting['posting_on'] < $original['posting_on'] || ($posted && isset($corrected[$posting['corrects_id']]))) {
                    throw new DomainException('A current tax correction does not identify a unique original provision.');
                }
                if ($posted) {
                    $corrected[$posting['corrects_id']] = true;
                }
            }
            if (! $journalRef) {
                continue;
            }
            $journal = $journals[$journalRef] ?? [];
            $source = $correction ? CurrentTaxPostings::REVERSAL : CurrentTaxPostings::PROVISION;
            $actual = [];
            foreach ($history['journal_lines'][$journalRef] ?? [] as $line) {
                $actual[$line['account_id']] = SupportedMinor::difference($line['debit_minor'], $line['credit_minor']);
            }
            ksort($expected);
            ksort($actual);
            if (isset($claimed[$journalRef]) || ($journal['source_type'] ?? null) !== $source || ($journal['status'] ?? null) !== 'posted'
                || $journal['entry_date'] !== $posting['posting_on'] || $expected !== $actual
                || count($actual) !== count($history['journal_lines'][$journalRef] ?? [])
                || ($journal['reverses_entry_id'] ?? null) !== ($original['journal_entry_id'] ?? null)
                || (isset($posting['reviewed_by'], $journal['posted_by']) && $posting['reviewed_by'] !== $journal['posted_by'])) {
                throw new DomainException('The current tax posting does not reconcile to the reviewed journal.');
            }
            $claimed[$journalRef] = true;
        }
        if (array_diff_key($journals, $claimed) !== []) {
            throw new DomainException('A current tax journal is missing its reviewed posting history.');
        }
    }

    private function account(string $kind, array $posting, array $accounts): string
    {
        $reference = $posting[$kind.'_account_id'] ?? '';
        $account = $accounts[$reference] ?? [];
        if (($account['subtype'] ?? null) !== CurrentTaxPostings::ACCOUNTS[$kind]
            || ($account['type'] ?? null) !== ($kind === 'expense' ? 'expense' : 'liability')) {
            throw new DomainException('A current tax posting has an invalid account mapping.');
        }

        return $reference;
    }
}

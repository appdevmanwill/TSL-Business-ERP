<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\CurrentTaxPostings;
use App\Services\CurrentTaxSettlements;
use App\Services\Money;
use DomainException;

final class CurrentTaxSettlementHistoryValidator
{
    public function check(array $history, string $currency): void
    {
        $actions = $history['current_tax_settlements'] ?? [];
        $journals = $history['settlement_journals'] ?? [];
        $remaining = $credits = $claimed = $reversed = [];
        $provisionReversals = [];
        foreach ($history['current_tax_postings'] as $posting) {
            if ($posting['status'] === 'posted' && isset($posting['corrects_id'])) {
                $provisionReversals[$posting['corrects_id']] = $posting['posting_on'];
            }
        }
        uasort($actions, fn (array $left, array $right) => [$left['settled_on'], (int) substr($left['journal_entry_id'] ?? ':0', 16)]
            <=> [$right['settled_on'], (int) substr($right['journal_entry_id'] ?? ':0', 16)]);
        foreach ($actions as $action) {
            $provisionRef = $action['current_tax_posting_id'];
            $provision = $history['current_tax_postings'][$provisionRef];
            $original = isset($action['corrects_id']) ? $actions[$action['corrects_id']] : null;
            $creditRef = $action['withholding_entry_id'] ?? null;
            $credit = $creditRef ? $history['withholding_entries'][$creditRef] : null;
            $account = $history['accounts'][$action['offset_account_id']];
            if ($action['functional_currency'] !== $currency || ($provision['status'] ?? null) !== 'posted' || isset($provision['corrects_id'])
                || $action['settled_on'] < $provision['posting_on']
                || (isset($action['prepared_by'], $action['reviewed_by']) && $action['prepared_by'] === $action['reviewed_by'])
                || ($account['type'] ?? null) !== 'asset') {
                $this->fail('The current tax settlement has invalid provision, currency or independent review evidence.');
            }
            $amount = SupportedMinor::sum([$action['cit_minor'], $action['levy_minor'], $action['top_up_minor']]);
            if ($amount <= 0 || ($action['source_currency'] === 'NGN' && $amount !== $action['source_minor'])) {
                $this->fail('The current tax settlement amounts do not reconcile to the NGN assessment.');
            }
            if ($credit) {
                if ($credit['direction'] !== 'receipt' || $credit['currency'] !== $action['source_currency'] || $credit['deducted_on'] > $action['settled_on']
                    || strcasecmp(trim($credit['authority']), $action['authority']) !== 0 || $credit['account_id'] !== $action['offset_account_id']
                    || ($account['subtype'] ?? null) !== 'tax' || $action['levy_minor'] || $action['top_up_minor']) {
                    $this->fail('The current tax offset does not match a customer withholding credit.');
                }
            } else {
                Money::assertCurrencyRate($currency, $action['source_currency'], $action['exchange_rate'] ?? '0');
                if (! in_array($account['subtype'] ?? null, ['cash', 'bank'], true)
                    || Money::baseAmount($action['source_minor'], $action['exchange_rate']) !== $action['source_base_minor']) {
                    $this->fail('The current tax payment does not match its recorded cash conversion.');
                }
            }
            if ($action['status'] !== 'posted') {
                continue;
            }
            if ($original) {
                foreach (['current_tax_posting_id', 'kind', 'withholding_entry_id', 'offset_account_id', 'fx_account_id', 'source_currency',
                    'functional_currency', 'source_minor', 'source_base_minor', 'exchange_rate', 'authority', 'cit_minor', 'levy_minor',
                    'top_up_minor', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor'] as $field) {
                    if (($action[$field] ?? null) !== ($original[$field] ?? null)) {
                        $this->fail('A settlement correction differs from the original source evidence.');
                    }
                }
                if ($original['status'] !== 'posted' || isset($original['corrects_id']) || ! isset($claimed[$original['journal_entry_id']])
                    || isset($reversed[$action['corrects_id']])) {
                    $this->fail('A settlement correction needs a unique preceding posted settlement.');
                }
                $reversed[$action['corrects_id']] = true;
            }
            if (isset($provisionReversals[$provisionRef]) && $action['settled_on'] > $provisionReversals[$provisionRef]) {
                $this->fail('A posted settlement follows correction of its provision.');
            }
            $expected = [];
            foreach (array_keys(CurrentTaxPostings::COMPONENTS) as $kind) {
                $remaining[$provisionRef][$kind] ??= [$provision[$kind.'_minor'], $provision[$kind.'_base_minor']];
                $this->apply($remaining[$provisionRef][$kind], $action[$kind.'_minor'], $action[$kind.'_base_minor'], (bool) $original);
                if ($action[$kind.'_minor'] > 0) {
                    $expected[$provision[$kind.'_account_id']] = $action[$kind.'_base_minor'];
                }
            }
            if ($credit) {
                $credits[$creditRef] ??= [$credit['amount_minor'], $credit['base_amount_minor']];
                $this->apply($credits[$creditRef], $action['source_minor'], $action['source_base_minor'], (bool) $original);
            }
            $journalRef = $action['journal_entry_id'];
            $journal = $journals[$journalRef] ?? [];
            if (isset($claimed[$journalRef]) || ($journal['source_type'] ?? null) !== ($original ? CurrentTaxSettlements::REVERSAL : CurrentTaxSettlements::POSTING)
                || ($journal['status'] ?? null) !== 'posted' || $journal['entry_date'] !== $action['settled_on']
                || ($journal['reverses_entry_id'] ?? null) !== ($original['journal_entry_id'] ?? null)
                || (isset($action['reviewed_by'], $journal['posted_by']) && $action['reviewed_by'] !== $journal['posted_by'])) {
                $this->fail('The current tax settlement has an inconsistent journal or reversal reference.');
            }
            $claimed[$journalRef] = true;
            $this->journal($action, $expected, $history['journal_lines'][$journalRef] ?? [], $history['accounts'], $original
                ? ($history['journal_lines'][$original['journal_entry_id']] ?? []) : []);
        }
        if (array_diff_key($journals, $claimed) !== []) {
            $this->fail('A current tax settlement journal is missing its history.');
        }
        foreach (array_keys($provisionReversals) as $ref) {
            foreach ($remaining[$ref] ?? [] as $kind => $balance) {
                if ($balance !== [$history['current_tax_postings'][$ref][$kind.'_minor'], $history['current_tax_postings'][$ref][$kind.'_base_minor']]) {
                    $this->fail('A corrected provision still has an applied tax settlement.');
                }
            }
        }
    }

    private function apply(array &$balance, int $amount, int $base, bool $reversal): void
    {
        if ($amount < 0 || $base < 0 || ($amount === 0) !== ($base === 0) || (! $reversal && $amount > 0
            && ($amount > $balance[0] || $base !== Money::proportion($balance[1], $amount, $balance[0])))) {
            $this->fail('The current tax settlement exceeds or does not reconcile to recorded carrying balances.');
        }
        $sign = $reversal ? 1 : -1;
        $balance = [SupportedMinor::sum([$balance[0], $sign * $amount]), SupportedMinor::sum([$balance[1], $sign * $base])];
    }

    private function journal(array $action, array $expected, array $lines, array $accounts, array $original): void
    {
        $inverse = isset($action['corrects_id']);
        $sign = $inverse ? -1 : 1;
        $fx = 0;
        $offsetRef = $action['offset_account_id'];
        $foreign = $action['kind'] === 'cash' && $action['source_currency'] !== $action['functional_currency'];
        $expectedOffset = $action['source_base_minor'];
        foreach ($lines as $line) {
            $account = $line['account_id'];
            $net = SupportedMinor::difference($line['debit_minor'], $line['credit_minor']);
            if ($account === $offsetRef) {
                if (! $offsetRef || ($foreign
                    ? ($line['native_currency'] ?? null) !== $action['source_currency'] || ($line['native_amount_minor'] ?? null) !== -$sign * $action['source_minor']
                    : isset($line['native_currency']) || $net !== -$sign * $expectedOffset)) {
                    $this->fail('The source amount does not match its current tax settlement journal.');
                }
                $expectedOffset = -$sign * $net;
                $offsetRef = null;

                continue;
            }
            if (isset($expected[$account])) {
                if ($net !== $sign * $expected[$account]) {
                    $this->fail('A current tax liability amount does not reconcile to its journal.');
                }
                unset($expected[$account]);

                continue;
            }
            if (($accounts[$account]['code'] ?? null) !== '6900' || ($accounts[$account]['type'] ?? null) !== 'expense') {
                $this->fail('An unsupported account appears in a current tax settlement journal.');
            }
            $fx = SupportedMinor::sum([$fx, $net]);
        }
        $base = SupportedMinor::sum([$action['cit_base_minor'], $action['levy_base_minor'], $action['top_up_base_minor']]);
        if ($expected !== [] || $offsetRef !== null || $expectedOffset <= 0 || $fx !== $sign * SupportedMinor::difference($expectedOffset, $base)
            || ($inverse && $this->lines($lines, $sign) !== $this->lines($original, 1))) {
            $this->fail('A current tax settlement journal does not reconcile to the approved amounts or original journal.');
        }
    }

    private function lines(array $lines, int $sign): array
    {
        $values = array_map(fn ($line) => [$line['account_id'], $sign * SupportedMinor::difference($line['debit_minor'], $line['credit_minor']),
            $line['native_currency'] ?? null, isset($line['native_amount_minor']) ? $sign * $line['native_amount_minor'] : null], $lines);
        sort($values);

        return $values;
    }

    private function fail(string $message): never
    {
        throw new DomainException($message);
    }
}

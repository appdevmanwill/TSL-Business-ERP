<?php

namespace App\Services\Portability;

use App\Services\DeferredTaxReviews;
use App\Services\DeferredTaxSchedule;
use DomainException;

final class DeferredTaxHistoryValidator
{
    public function check(array $history, string $currency): void
    {
        $reviews = $history['deferred_tax_reviews'] ?? [];
        uasort($reviews, fn ($left, $right) => [$left['reported_on'], $this->index($left['ref'])]
            <=> [$right['reported_on'], $this->index($right['ref'])]);
        $accounts = $history['accounts'] ?? [];
        $journals = $history['journal_entries'] ?? [];
        $opening = [];
        $previous = null;
        $claimed = [];
        foreach ($reviews as $review) {
            $prior = $review['prior_review_id'] ?? null;
            if ($review['currency'] !== $currency || ($prior && ! isset($opening[$prior]))
                || (isset($review['prepared_by'], $review['reviewed_by']) && $review['prepared_by'] === $review['reviewed_by'])) {
                throw new DomainException('Deferred tax evidence has invalid currency, prior schedule or independent review data.');
            }
            $items = $history['deferred_tax_items'][$review['ref']] ?? [];
            if ($items === []) {
                throw new DomainException('A deferred tax review is missing its schedule items.');
            }
            $oldItems = $prior ? ($history['deferred_tax_items'][$prior] ?? []) : [];
            $identities = $this->identity($items, $accounts);
            foreach ($this->identity($oldItems, $accounts) as $code => $identity) {
                if (($identities[$code] ?? null) !== $identity) {
                    throw new DomainException('A deferred tax schedule omits or changes the identity of a carried-forward item.');
                }
            }
            $mapping = $this->mapping($review, $accounts, $prior ? $reviews[$prior] : []);
            $target = DeferredTaxSchedule::totals($items);
            if ($review['status'] !== 'posted') {
                continue;
            }
            if ($prior !== $previous) {
                throw new DomainException('The posted deferred tax schedules do not form a chronological review chain.');
            }
            $previous = $review['ref'];
            $before = $prior ? $opening[$prior] : DeferredTaxSchedule::totals([]);
            $opening[$previous] = $target;
            $expected = DeferredTaxSchedule::journal($before, $target, $mapping);
            $source = $review['journal_entry_id'] ?? null;
            if ($expected === [] && ! $source) {
                continue;
            }
            $journal = $journals[$source] ?? [];
            $actual = array_map(fn ($line) => [
                'account_id' => $this->index($line['account_id']), 'debit_minor' => $line['debit_minor'], 'credit_minor' => $line['credit_minor'],
            ], $history['journal_lines'][$source] ?? []);
            if (! $source || isset($claimed[$source]) || ($journal['status'] ?? null) !== 'posted'
                || ($journal['entry_date'] ?? null) !== $review['reported_on'] || $actual !== $expected
                || (isset($journal['posted_by'], $review['reviewed_by']) && $journal['posted_by'] !== $review['reviewed_by'])) {
                throw new DomainException('The deferred tax journal does not match the reviewed movement.');
            }
            $claimed[$source] = true;
        }
        if (array_diff_key($journals, $claimed) !== []) {
            throw new DomainException('A deferred tax journal is missing its reviewed schedule.');
        }
    }

    private function identity(array $items, array $accounts): array
    {
        $identity = $used = [];
        foreach ($items as $item) {
            if (isset($identity[$item['code']]) || (isset($item['source_offset_account_id']) && ! isset($item['source_account_id']))) {
                throw new DomainException('Deferred tax item codes or ledger sources are inconsistent.');
            }
            $identity[$item['code']] = [$item['kind'], $item['authority'], $item['attribution']];
            foreach (['source_account_id', 'source_offset_account_id'] as $field) {
                if (! isset($item[$field])) {
                    continue;
                }
                $source = $item[$field];
                $account = $accounts[$source] ?? [];
                if (isset($used[$source]) || ($account['type'] ?? null) !== $item['kind']
                    || in_array($account['subtype'] ?? null, DeferredTaxReviews::ACCOUNTS, true)) {
                    throw new DomainException('A deferred tax item has an invalid or duplicated carrying value source.');
                }
                $used[$source] = true;
            }
            $computed = DeferredTaxSchedule::measure($item + ['recognition_reference' => 'Evidence retained in the original schedule']);
            foreach ($computed as $field => $amount) {
                if ($item[$field] !== $amount) {
                    throw new DomainException('The deferred tax item does not reconcile to its recorded rate and basis.');
                }
            }
        }

        return $identity;
    }

    private function mapping(array $review, array $accounts, array $prior): array
    {
        $mapping = [];
        foreach (DeferredTaxReviews::ACCOUNTS as $kind => $subtype) {
            $key = $kind.'_account_id';
            $source = $review[$key] ?? null;
            $account = $accounts[$source] ?? [];
            $type = in_array($kind, ['oci', 'equity'], true) ? 'equity' : $kind;
            if ((isset($prior[$key]) && $prior[$key] !== $source) || ($source && (($account['subtype'] ?? null) !== $subtype || ($account['type'] ?? null) !== $type))) {
                throw new DomainException('The deferred tax review has an inconsistent account mapping.');
            }
            $mapping[$key] = $source ? $this->index($source) : null;
        }

        return $mapping;
    }

    private function index(string $reference): int
    {
        return (int) substr($reference, strrpos($reference, ':') + 1);
    }
}

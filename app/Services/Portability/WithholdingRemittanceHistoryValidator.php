<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\WithholdingRemittanceReturns;
use DomainException;

final class WithholdingRemittanceHistoryValidator
{
    public function check(array $history, string $functionalCurrency): void
    {
        $receipts = $history['withholding_remittances'] ?? [];
        $deductions = $history['withholding_entries'] ?? [];
        $items = $history['withholding_remittance_items'] ?? [];
        $returns = $history['withholding_remittance_returns'] ?? [];
        $returnJournals = $history['return_journals'] ?? [];
        if ($items === [] && $returns === [] && $returnJournals === []) {
            return; // Legacy archives recorded only the original deduction link.
        }
        $originalItems = [];
        $movements = [];
        $firstReceipt = [];
        foreach ($receipts as $ref => $receipt) {
            $receiptJournal = $history['receipt_journals'][$ref] ?? null;
            $journalRef = $receiptJournal['ref'] ?? $ref;
            $linked = [];
            foreach ($items[$ref] ?? [] as $line) {
                $id = $line['deduction_id'] ?? '';
                $deduction = $deductions[$id] ?? [];
                if (! $deduction || isset($linked[$id]) || ($deduction['direction'] ?? null) !== 'payment'
                    || ($deduction['authority'] ?? null) !== $receipt['authority'] || ($deduction['currency'] ?? null) !== $receipt['currency']
                    || ($deduction['deducted_on'] ?? '') > $receipt['remittance_date']
                    || isset($line['amount_minor']) !== isset($line['base_amount_minor'])) {
                    $this->fail();
                }
                $amount = $line['amount_minor'] ?? $deduction['amount_minor'];
                $base = $line['base_amount_minor'] ?? $deduction['base_amount_minor'];
                if ($amount <= 0 || $amount > $deduction['amount_minor'] || $base < 0 || $base > $deduction['base_amount_minor']) {
                    $this->fail();
                }
                $linked[$id] = $amount;
                $originalItems[$ref][$line['ref']] = ['amount_minor' => $amount, 'base_amount_minor' => $base, 'deduction_id' => $id,
                    'account_id' => $deduction['account_id']];
                $movements[$id][] = [$receipt['remittance_date'], $journalRef, $amount, $base];
                if (! isset($firstReceipt[$id]) || strnatcmp($ref, $firstReceipt[$id]) < 0) {
                    $firstReceipt[$id] = $ref;
                }
            }
            if ($linked === [] || SupportedMinor::sum($linked) !== $receipt['amount_minor']) {
                $this->fail();
            }
            if ($receiptJournal !== null) {
                $control = [];
                foreach ($originalItems[$ref] as $item) {
                    $account = $item['account_id'];
                    $control[$account] = ($control[$account] ?? 0) + $item['base_amount_minor'];
                }
                $posted = array_fill_keys(array_keys($control), 0);
                foreach ($history['journal_lines'][$journalRef] ?? [] as $line) {
                    if (array_key_exists($line['account_id'], $posted)) {
                        $posted[$line['account_id']] += $line['debit_minor'] - $line['credit_minor'];
                    }
                }
                if ($control !== $posted) {
                    $this->fail();
                }
            }
        }

        $returned = [];
        $lastDate = [];
        $claims = [];
        $receiptsUsed = [];
        $returnItems = $history['return_items'] ?? [];
        uksort($returns, 'strnatcmp');
        foreach ($returns as $ref => $return) {
            $receiptRef = $return['remittance_id'] ?? '';
            $receipt = $receipts[$receiptRef] ?? [];
            $status = $return['status'];
            $decided = $status !== 'pending';
            $journal = $return['journal_entry_id'] ?? null;
            if (! $receipt || ! isset($return['prepared_by'], $return['cash_account_id'], $return['cash_currency'])
                || ($return['returned_on'] ?? '') < $receipt['remittance_date']
                || ($return['returned_on'] ?? '') < ($lastDate[$receiptRef] ?? '')
                || $decided !== isset($return['reviewed_by']) || $decided !== isset($return['reviewed_at'])
                || $return['prepared_by'] === ($return['reviewed_by'] ?? null) || ($status === 'approved') !== isset($journal)) {
                $this->fail();
            }
            if (isset($claims[$receiptRef])) {
                $this->fail();
            }
            if ($status === 'pending') {
                $claims[$receiptRef] = true;
            }
            if ($status !== 'declined') {
                $key = mb_strtolower(trim($return['evidence_reference'] ?? ''));
                if ($key === '' || isset($receiptsUsed[$key])) {
                    $this->fail();
                }
                $receiptsUsed[$key] = true;
            }
            $original = $history['receipt_journals'][$receiptRef] ?? [];
            $correction = $returnJournals[$journal] ?? [];
            $lines = $history['journal_lines'] ?? [];
            $itemsForReceipt = $originalItems[$receiptRef] ?? [];
            $prior = $returned[$receiptRef] ?? [];
            $allocated = [];
            if (! isset($return['deduction_minor'])) {
                if (isset($returnItems[$ref]) || isset($return['rate_base_minor']) || isset($return['book_cash_minor']) || $prior !== []) {
                    $this->fail();
                }
                $allocated = $itemsForReceipt;
                if ($status === 'approved') {
                    $this->assertInverse($ref, $return, $receipt, $original, $correction, $lines, $functionalCurrency);
                }
            } else {
                foreach ($returnItems[$ref] ?? [] as $row) {
                    $itemRef = $row['remittance_item_id'] ?? '';
                    $item = $itemsForReceipt[$itemRef] ?? [];
                    $used = $prior[$itemRef] ?? 0;
                    if (! $item || isset($allocated[$itemRef]) || $row['amount_minor'] <= 0 || $item['amount_minor'] < $row['amount_minor'] + $used
                        || $row['base_amount_minor'] !== WithholdingRemittanceReturns::allocatedShare($item['base_amount_minor'], $used,
                            $row['amount_minor'], $item['amount_minor'])) {
                        $this->fail();
                    }
                    $allocated[$itemRef] = array_replace($item, ['amount_minor' => $row['amount_minor'], 'base_amount_minor' => $row['base_amount_minor']]);
                }
                $amount = SupportedMinor::sum(array_column($allocated, 'amount_minor'));
                if ($amount <= 0 || $amount !== $return['deduction_minor']) {
                    $this->fail();
                }
                $this->assertAllocated($ref, $return, $receipt, $original, $correction, $lines, $functionalCurrency,
                    SupportedMinor::sum($prior), $allocated, $history['fx_account'] ?? null);
            }
            if ($status === 'approved') {
                foreach ($allocated as $itemRef => $line) {
                    $returned[$receiptRef][$itemRef] = ($prior[$itemRef] ?? 0) + $line['amount_minor'];
                    $movements[$line['deduction_id']][] = [$return['returned_on'], $journal, -$line['amount_minor'], -$line['base_amount_minor']];
                }
                $lastDate[$receiptRef] = $return['returned_on'];
                unset($returnJournals[$journal]);
            }
            unset($returnItems[$ref]);
        }
        if ($returnJournals !== [] || $returnItems !== []) {
            $this->fail();
        }
        foreach ($deductions as $ref => $deduction) {
            if (($firstReceipt[$ref] ?? null) !== ($deduction['withholding_remittance_id'] ?? null)) {
                $this->fail();
            }
            $entries = $movements[$ref] ?? [];
            usort($entries, fn ($a, $b) => ($a[0] <=> $b[0]) ?: strnatcmp($a[1], $b[1]));
            $amount = $base = 0;
            foreach ($entries as [, , $movement, $baseMovement]) {
                $amount += $movement;
                $base += $baseMovement;
                if ($amount < 0 || $amount > $deduction['amount_minor'] || $base < 0 || $base > $deduction['base_amount_minor']) {
                    $this->fail();
                }
            }
        }
    }

    private function assertAllocated(string $ref, array $return, array $receipt, array $original, array $correction, array $lines,
        string $currency, int $prior, array $items, ?string $fxAccount): void
    {
        $cashLines = array_values(array_filter($lines[$original['ref'] ?? ''] ?? [], fn ($line) => $line['account_id'] === $receipt['cash_account_id']));
        $cash = $cashLines[0] ?? [];
        $native = $cash['native_amount_minor'] ?? null;
        $amount = $return['deduction_minor'];
        $total = $receipt['amount_minor'];
        if (($original['status'] ?? null) !== 'posted' || ($original['entry_date'] ?? null) !== $receipt['remittance_date']
            || count($cashLines) !== 1 || $cash['debit_minor'] !== 0 || $cash['credit_minor'] <= 0
            || ($native !== null && (-$native !== $total || $cash['native_currency'] !== $receipt['currency']))
            || ($cash['native_currency'] ?? $currency) !== $return['cash_currency'] || $prior + $amount > $total
            || ($return['book_cash_minor'] ?? 0) <= 0 || ! isset($return['rate_base_minor'])
            || $return['cash_minor'] !== WithholdingRemittanceReturns::allocatedShare($native === null ? $cash['credit_minor'] : -$native, $prior, $amount, $total)
            || $return['book_cash_minor'] !== WithholdingRemittanceReturns::allocatedShare($cash['credit_minor'], $prior, $amount, $total)
            || $return['rate_base_minor'] !== WithholdingRemittanceReturns::allocatedShare($receipt['base_amount_minor'], $prior, $amount, $total)) {
            $this->fail();
        }
        if ($return['status'] !== 'approved') {
            return;
        }
        $this->assertCorrection($ref, $return, $original, $correction);
        $book = $return['book_cash_minor'];
        $expected = [[$return['cash_account_id'], $book, 0, $cash['native_currency'] ?? null, $native === null ? null : $return['cash_minor']]];
        $control = [];
        foreach ($items as $item) {
            $account = $item['account_id'];
            $control[$account] = ($control[$account] ?? 0) + $item['base_amount_minor'];
        }
        foreach (array_filter($control) as $account => $credit) {
            $expected[] = [$account, 0, $credit, null, null];
        }
        $fx = SupportedMinor::difference($book, SupportedMinor::sum($control));
        if ($fx !== 0) {
            $expected[] = [$fxAccount, max(0, -$fx), max(0, $fx), null, null];
        }
        $this->assertLines($expected, $lines[$correction['ref']] ?? []);
    }

    private function assertInverse(string $ref, array $return, array $receipt, array $original, array $correction, array $lines, string $currency): void
    {
        $this->assertCorrection($ref, $return, $original, $correction);
        $expected = [];
        $cashSeen = false;
        foreach ($lines[$original['ref']] ?? [] as $line) {
            $account = $line['account_id'];
            if ($account === $receipt['cash_account_id']) {
                $native = $line['native_amount_minor'] ?? null;
                if ($cashSeen || $line['debit_minor'] !== 0 || $line['credit_minor'] <= 0
                    || ($line['native_currency'] ?? $currency) !== $return['cash_currency']
                    || ($native === null ? $line['credit_minor'] : -$native) !== $return['cash_minor']) {
                    $this->fail();
                }
                $cashSeen = true;
                $account = $return['cash_account_id'];
            }
            $expected[] = [$account, $line['credit_minor'], $line['debit_minor'], $line['native_currency'] ?? null,
                isset($line['native_amount_minor']) ? -$line['native_amount_minor'] : null];
        }
        if (! $cashSeen) {
            $this->fail();
        }
        $this->assertLines($expected, $lines[$correction['ref']] ?? []);
    }

    private function assertCorrection(string $ref, array $return, array $original, array $correction): void
    {
        $source = 'source:'.hash('sha256', WithholdingRemittanceReturns::SOURCE.'|'.substr($ref, strlen('withholding_remittance_returns:')));
        if (($original['status'] ?? null) !== 'posted' || ($correction['status'] ?? null) !== 'posted'
            || ($correction['source_id'] ?? null) !== $source || ($correction['reverses_entry_id'] ?? null) !== $original['ref']
            || ($correction['entry_date'] ?? null) !== $return['returned_on']) {
            $this->fail();
        }
    }

    private function assertLines(array $expected, array $lines): void
    {
        $actual = array_map(fn (array $line) => [$line['account_id'], $line['debit_minor'], $line['credit_minor'],
            $line['native_currency'] ?? null, $line['native_amount_minor'] ?? null], $lines);
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            $this->fail();
        }
    }

    private function fail(): never
    {
        throw new DomainException('Withholding remittances and returns do not reconcile to their deductions and posted journals.');
    }
}

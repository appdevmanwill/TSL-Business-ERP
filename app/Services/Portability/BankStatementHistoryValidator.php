<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\BankLedgerCutovers;
use App\Services\BankStatementMatching;
use DomainException;

final class BankStatementHistoryValidator
{
    public function check(array $statements, array $groups, array $banks, array $journals, array $lines, string $functionalCurrency): void
    {
        $claimed = [];
        foreach ($statements as $statement) {
            if (($statement['matched_type'] ?? null) === 'journal_line' && isset($statement['matched_id'])) {
                $claimed[$statement['matched_id']] = true;
            }
        }
        foreach ($statements as $ref => $statement) {
            if (($statement['matched_type'] ?? null) !== BankStatementMatching::GROUP) {
                continue;
            }
            $bank = $banks[$statement['bank_account_id'] ?? ''] ?? [];
            $links = $groups[$ref] ?? [];
            $target = SupportedMinor::amount($statement['amount_minor'] ?? 0);
            if (($statement['status'] ?? null) !== 'matched' || isset($statement['matched_id'])
                || ! isset($bank['currency'], $bank['ledger_account_id'], $statement['currency'], $statement['amount_minor'])
                || $bank['currency'] !== $statement['currency'] || $target === 0
                || count($links) < 2 || count($links) > BankStatementMatching::MAX_LINES
                || ! isset($statement['transaction_date']) || ($bank['ledger_opened_on'] ?? '') > $statement['transaction_date']) {
                $this->fail();
            }
            $amounts = [];
            foreach ($links as $link) {
                $id = $link['journal_line_id'] ?? '';
                $line = $lines[$id] ?? [];
                $journal = $journals[$line['journal_entry_id'] ?? ''] ?? [];
                if (isset($claimed[$id]) || ($line['account_id'] ?? null) !== $bank['ledger_account_id']
                    || ($journal['status'] ?? null) !== 'posted' || ($journal['source_type'] ?? null) === BankLedgerCutovers::SOURCE
                    || ($bank['ledger_opened_on'] ?? '') > ($journal['entry_date'] ?? '')
                    || ($bank['currency'] !== $functionalCurrency && (($line['native_currency'] ?? null) !== $bank['currency'] || ! isset($line['native_amount_minor'])))) {
                    $this->fail();
                }
                $amount = $bank['currency'] === $functionalCurrency ? SupportedMinor::difference($line['debit_minor'], $line['credit_minor'])
                    : SupportedMinor::amount($line['native_amount_minor']);
                if ($amount === 0) {
                    $this->fail();
                }
                $amounts[] = $amount;
                $claimed[$id] = true;
            }
            if (array_sum($amounts) !== $target) {
                $this->fail();
            }
            unset($groups[$ref]);
        }
        if ($groups !== []) {
            $this->fail();
        }
    }

    private function fail(): never
    {
        throw new DomainException('Grouped bank statement matches do not reconcile to distinct posted lines and the recorded amount.');
    }
}

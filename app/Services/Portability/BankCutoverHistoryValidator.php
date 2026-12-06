<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\BankLedgerCutovers;
use DomainException;

final class BankCutoverHistoryValidator
{
    public function check(array $cutovers, array $allocations, array $banks, array $journals, array $journalLines, string $currency): void
    {
        $opened = [];
        foreach ($cutovers as $ref => $cutover) {
            $source = $cutover['source_account_id'] ?? null;
            $date = $cutover['effective_on'] ?? null;
            $status = $cutover['status'] ?? null;
            $approved = $status === 'approved';
            $decided = in_array($status, ['approved', 'declined'], true);
            $lines = $allocations[$ref] ?? [];
            if (! isset($source, $date, $cutover['prepared_by'], $cutover['pool_balance_minor'], $cutover['retained_balance_minor'])
                || ! in_array($status, ['approved', 'pending', 'declined'], true) || count($lines) < 2
                || ($cutover['currency'] ?? null) !== $currency || $decided !== isset($cutover['reviewed_by'])
                || $decided !== isset($cutover['reviewed_at']) || $cutover['prepared_by'] === ($cutover['reviewed_by'] ?? null)
                || ($cutover['retained_balance_minor'] !== 0 && empty($cutover['retained_evidence']))) {
                $this->fail();
            }
            $targets = [];
            $selected = [];
            foreach ($lines as $line) {
                $target = $line['target_account_id'] ?? null;
                $bankRef = $line['bank_account_id'] ?? null;
                $bank = $banks[$bankRef] ?? [];
                if (! isset($target, $line['opening_balance_minor']) || ! $bank || empty($line['statement_reference'])
                    || $target === $source || isset($selected[$bankRef]) || isset($targets[$target])) {
                    $this->fail();
                }
                if ($approved) {
                    if (isset($opened[$bankRef]) || ($bank['currency'] ?? null) !== $currency
                        || ($bank['ledger_opened_on'] ?? null) !== $date || ($bank['ledger_account_id'] ?? null) !== $target) {
                        $this->fail();
                    }
                    $opened[$bankRef] = true;
                }
                $selected[$bankRef] = true;
                $targets[$target] = $line['opening_balance_minor'];
            }
            if (SupportedMinor::sum([$cutover['retained_balance_minor'], ...array_values($targets)]) !== $cutover['pool_balance_minor']) {
                $this->fail();
            }
            $expected = array_filter($targets + [$source => SupportedMinor::difference($cutover['retained_balance_minor'], $cutover['pool_balance_minor'])]);
            $journalRef = $cutover['journal_entry_id'] ?? null;
            if (isset($journalRef) !== ($approved && $expected !== [])) {
                $this->fail();
            }
            if ($journalRef) {
                $this->journal($ref, $date, $journals[$journalRef] ?? [], $journalLines[$journalRef] ?? [], $expected);
                unset($journals[$journalRef]);
            }
        }
        foreach ($banks as $ref => $bank) {
            if (isset($bank['ledger_opened_on']) && ! isset($opened[$ref])) {
                $this->fail();
            }
        }
        if ($journals !== []) {
            $this->fail();
        }
    }

    private function journal(string $cutoverRef, string $date, array $journal, array $lines, array $expected): void
    {
        $sourceId = substr($cutoverRef, strlen('bank_ledger_cutovers:'));
        if (($journal['source_id'] ?? null) !== 'source:'.hash('sha256', BankLedgerCutovers::SOURCE.'|'.$sourceId)
            || ($journal['status'] ?? null) !== 'posted' || ($journal['entry_date'] ?? null) !== $date || count($lines) !== count($expected)) {
            $this->fail();
        }
        foreach ($lines as $line) {
            $account = $line['account_id'];
            if (isset($line['native_amount_minor']) || ($expected[$account] ?? null) !== SupportedMinor::difference($line['debit_minor'], $line['credit_minor'])) {
                $this->fail();
            }
            unset($expected[$account]);
        }
    }

    private function fail(): never
    {
        throw new DomainException('Reviewed bank ledger openings do not reconcile to the source pool, dedicated profiles or opening journal.');
    }
}

<?php

namespace App\Services;

use App\Domain\Accounting\LedgerInvariant;
use App\Models\Account;
use App\Models\JournalEntry;
use DomainException;
use Illuminate\Support\Facades\DB;

class JournalService
{
    public function __construct(private SequenceService $seq, private PeriodLockService $periods, private AuditService $audit) {}

    public function post(int $companyId, string $date, string $description, array $lines, ?string $sourceType = null, ?int $sourceId = null, ?int $userId = null, array $meta = []): JournalEntry
    {
        return DB::transaction(function () use ($companyId, $date, $description, $lines, $sourceType, $sourceId, $userId, $meta) {
            $this->periods->assertOpen($companyId, $date);
            $description = trim($description);
            if ($description === '' || mb_strlen($description) > 255) {
                throw new DomainException('Journal description must contain between 1 and 255 characters.');
            }
            $clean = [];
            foreach ($lines as $line) {
                if (! is_array($line) || ! isset($line['account_id']) || ! filter_var($line['account_id'], FILTER_VALIDATE_INT) || (int) $line['account_id'] <= 0) {
                    throw new DomainException('Each journal line requires a valid account.');
                }
                foreach (['debit_minor', 'credit_minor'] as $key) {
                    $value = $line[$key] ?? 0;
                    if ((! is_int($value) && ! (is_string($value) && preg_match('/^\d+$/D', $value))) || strlen((string) $value) > 16 || (int) $value < 0 || (int) $value > Money::MAX_MINOR) {
                        throw new DomainException('Journal amounts must be nonnegative integer minor units.');
                    }
                    $line[$key] = (int) $value;
                }
                $account = Account::where('company_id', $companyId)->findOrFail($line['account_id']);
                if (! $account->active) {
                    throw new DomainException('Inactive account: '.$account->code);
                }
                // Dimensions are not accepted until their tenant-scoped contract is implemented.
                $clean[] = [
                    'account_id' => $account->id,
                    'debit_minor' => $line['debit_minor'],
                    'credit_minor' => $line['credit_minor'],
                    'memo' => isset($line['memo']) ? mb_substr((string) $line['memo'], 0, 255) : null,
                ];
            }
            $totals = LedgerInvariant::assertBalanced($clean);
            if ($totals['debit_minor'] > Money::MAX_MINOR || $totals['credit_minor'] > Money::MAX_MINOR) {
                throw new DomainException('Journal total exceeds the supported monetary range.');
            }
            $entry = JournalEntry::create([
                'company_id' => $companyId,
                'entry_no' => $this->seq->next($companyId, 'journal', 'JRN-'),
                'entry_date' => $date,
                'description' => $description,
                'status' => 'draft',
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reverses_entry_id' => $sourceType === 'journal_reversal' ? $sourceId : null,
                'created_by' => $userId,
                'metadata' => $meta,
            ]);
            foreach ($clean as $line) {
                $entry->lines()->create($line);
            }
            $entry->update(['status' => 'posted', 'posted_by' => $userId, 'posted_at' => now()]);
            $this->audit->record('journal.posted', $entry, [], $totals, $meta, $companyId, $userId);

            return $entry->load('lines.account');
        });
    }

    public function reverse(JournalEntry $entry, string $date, string $reason, ?int $userId = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $reason, $userId) {
            $entry = JournalEntry::where('company_id', $entry->company_id)->lockForUpdate()->findOrFail($entry->id);
            if ($entry->status !== 'posted' || $entry->reversal()->exists()) {
                throw new DomainException('Journal cannot be reversed.');
            }
            if (! in_array($entry->source_type, [null, 'manual_journal'], true)) {
                throw new DomainException('Use the originating workflow to correct source transactions; direct reversal would break its balances.');
            }
            if (mb_strlen(trim($reason)) < 8 || mb_strlen($reason) > 500) {
                throw new DomainException('Give a reversal reason between 8 and 500 characters.');
            }
            $lines = $entry->lines()->get()->map(fn ($line) => [
                'account_id' => $line->account_id,
                'debit_minor' => (int) $line->credit_minor,
                'credit_minor' => (int) $line->debit_minor,
                'memo' => 'Reversal: '.$reason,
            ])->all();

            return $this->post(
                $entry->company_id, $date,
                mb_substr('Reversal of '.$entry->entry_no.': '.$reason, 0, 255),
                $lines, 'journal_reversal', $entry->id, $userId,
                ['reverses' => $entry->entry_no, 'reason' => $reason]
            );
        });
    }
}

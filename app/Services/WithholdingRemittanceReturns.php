<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use App\Models\WithholdingRemittance;
use App\Models\WithholdingRemittanceReturn;
use DomainException;
use Illuminate\Support\Facades\DB;

final class WithholdingRemittanceReturns
{
    public const SOURCE = 'withholding_remittance_reversal';

    public function __construct(private PeriodLockService $periods, private JournalService $journals, private AuditService $audit,
        private WithholdingRemittanceHistory $history) {}

    public function prepare(Company $company, User $actor, WithholdingRemittance $remittance, array $data): WithholdingRemittanceReturn
    {
        abort_unless($remittance->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);
        $date = $data['returned_on'];
        if ($date < $remittance->remittance_date->toDateString() || $date > $company->localNow()->toDateString()) {
            throw new DomainException('Use the confirmed return date, on or after the remittance and through today.');
        }
        $reference = trim($data['evidence_reference']);
        $digest = hash('sha256', mb_strtolower($reference));

        return DB::transaction(function () use ($company, $actor, $remittance, $data, $date, $reference, $digest) {
            $this->periods->assertOpen($company->id, $date);
            $remittance = WithholdingRemittance::where('company_id', $company->id)->lockForUpdate()->findOrFail($remittance->id);
            if ($remittance->activeReturn()->lockForUpdate()->first(['id'])) {
                throw new DomainException('A return for this remittance is already pending or approved.');
            }
            if (WithholdingRemittanceReturn::where('company_id', $company->id)->where('claimed_evidence_digest', $digest)
                ->lockForUpdate()->first(['id'])) {
                throw new DomainException('This cash return reference is already recorded.');
            }
            $selection = isset($data['allocations']) ? array_column($data['allocations'], 'amount', 'item_id') : null;
            if ($selection !== null && count($selection) !== count($data['allocations'])) {
                throw new DomainException('Allocate each original deduction only once per return.');
            }
            $plan = $this->plan($company, $remittance, $date, $selection);
            if (Money::fromDecimal($data['cash_amount']) !== $plan['totals']['cash_minor']) {
                throw new DomainException('The confirmed cash must match the amounts allocated to the original receipt.');
            }
            $this->assertCashAccount($company, (int) $data['cash_account_id'], $plan['totals']['cash_currency']);
            $record = WithholdingRemittanceReturn::create([
                'company_id' => $company->id, 'remittance_id' => $remittance->id, 'claimed_remittance_id' => $remittance->id,
                'cash_account_id' => $data['cash_account_id'],
                'returned_on' => $date, 'evidence_reference' => $reference, 'claimed_evidence_digest' => $digest,
                'reason' => $data['reason'], 'prepared_by' => $actor->id, 'status' => 'pending',
            ] + $plan['totals']);
            DB::table('withholding_remittance_return_items')->insert(array_map(fn (array $item) => [
                'return_id' => $record->id, 'remittance_item_id' => $item['id'],
                'amount_minor' => $item['amount_minor'], 'base_amount_minor' => $item['base_amount_minor'],
            ], $plan['items']));
            $this->record($record, $actor);

            return $record;
        }, 3);
    }

    public function review(Company $company, User $actor, WithholdingRemittanceReturn $record, bool $approve, ?string $note): void
    {
        abort_unless($record->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $record, $approve, $note) {
            if ($approve) {
                $this->periods->assertOpen($company->id, $record->returned_on->toDateString());
            }
            $remittance = WithholdingRemittance::where('company_id', $company->id)->lockForUpdate()->findOrFail($record->remittance_id);
            $record = WithholdingRemittanceReturn::where('company_id', $company->id)->lockForUpdate()->findOrFail($record->id);
            abort_if(! $record->prepared_by || $record->prepared_by === $actor->id, 403, 'An independent Finance user must review this return.');
            if ($record->status !== 'pending' || $record->claimed_remittance_id !== $remittance->id) {
                throw new DomainException('This remittance return already has a decision.');
            }
            $journal = $approve ? $this->postJournal($company, $actor, $record, $remittance) : null;
            $record->update(['status' => $approve ? 'approved' : 'declined', 'journal_entry_id' => $journal,
                'claimed_remittance_id' => null, 'claimed_evidence_digest' => $approve ? $record->claimed_evidence_digest : null,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            $this->record($record, $actor);
        }, 3);
    }

    public function originalCash(Company $company, WithholdingRemittance $remittance): ?array
    {
        $journal = $remittance->journal;
        if (! $journal || $journal->company_id !== $company->id || $journal->entry_date->toDateString() !== $remittance->remittance_date->toDateString()) {
            return null;
        }
        $cash = $journal->lines->where('account_id', $remittance->cash_account_id);
        if ($cash->count() !== 1 || $cash->first()->credit_minor <= 0 || (int) $cash->first()->debit_minor !== 0) {
            return null;
        }
        $cash = $cash->first();
        if ($cash->native_amount_minor !== null && (-$cash->native_amount_minor !== (int) $remittance->amount_minor || $cash->native_currency !== $remittance->currency)) {
            return null;
        }

        return ['currency' => $cash->native_currency ?? $company->base_currency,
            'minor' => $cash->native_currency ? -$cash->native_amount_minor : SupportedMinor::amount($cash->credit_minor),
            'book_minor' => SupportedMinor::amount($cash->credit_minor)];
    }

    public function availableItems(Company $company, array $receiptIds, bool $lock = false): array
    {
        $items = $this->history->items($company->id)->whereIn('receipt.id', $receiptIds)
            ->join('payment_allocations as payment_line', 'payment_line.id', '=', 'deduction.payment_allocation_id')
            ->join('business_documents as document', 'document.id', '=', 'payment_line.business_document_id')
            ->selectRaw('line.id, line.remittance_id, document.number AS document_number, deduction.account_id,
                COALESCE(line.amount_minor, deduction.amount_minor) AS amount_minor, COALESCE(line.base_amount_minor, deduction.base_amount_minor) AS base_amount_minor')
            ->orderBy('line.id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $returns = $this->history->returnedItems($company->id)->whereIn('receipt.id', $receiptIds)
            ->selectRaw('line.id, reversal.returned_on, COALESCE(allocation.amount_minor, line.amount_minor, deduction.amount_minor) AS amount_minor')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->groupBy('id');

        return $items->map(function ($item) use ($returns) {
            $previous = $returns->get($item->id, collect());
            $used = SupportedMinor::sum($previous->pluck('amount_minor'));

            return array_replace((array) $item, ['remaining_minor' => SupportedMinor::difference($item->amount_minor, $used),
                'latest_returned_on' => $previous->max('returned_on')]);
        })->groupBy('remittance_id')->map(fn ($group) => $group->values()->all())->all();
    }

    private function plan(Company $company, WithholdingRemittance $remittance, string $date, ?array $selection): array
    {
        $cash = $this->originalCash($company, $remittance);
        $items = collect($this->availableItems($company, [$remittance->id], lock: true)[$remittance->id] ?? [])->keyBy('id');
        if (! $cash || $items->isEmpty() || SupportedMinor::sum($items->pluck('amount_minor')) !== (int) $remittance->amount_minor
            || $items->max('latest_returned_on') > $date
            || $remittance->journal->reversal()->where('status', 'posted')->where('source_type', '<>', self::SOURCE)->exists()) {
            throw new DomainException('Record a return supported by the original journal and dated after prior returns for that receipt.');
        }
        $selection ??= $items->where('remaining_minor', '>', 0)->mapWithKeys(fn ($item) => [$item['id'] => Money::toDecimal($item['remaining_minor'])])->all();
        $allocated = [];
        foreach ($selection as $id => $input) {
            $item = $items->get($id);
            $amount = Money::fromDecimal($input);
            if (! $item || $amount <= 0 || $amount > $item['remaining_minor']) {
                throw new DomainException('Allocate the return only to the outstanding amounts on this original receipt.');
            }
            $allocated[] = ['id' => (int) $id, 'account_id' => (int) $item['account_id'], 'amount_minor' => $amount,
                'base_amount_minor' => self::allocatedShare($item['base_amount_minor'], $item['amount_minor'] - $item['remaining_minor'], $amount, $item['amount_minor'])];
        }
        $amount = SupportedMinor::sum(array_column($allocated, 'amount_minor'));
        $prior = SupportedMinor::difference($remittance->amount_minor, SupportedMinor::sum($items->pluck('remaining_minor')));
        if ($amount <= 0 || $prior < 0 || $prior + $amount > $remittance->amount_minor) {
            throw new DomainException('Choose at least one amount still returnable on the original receipt.');
        }
        $bookCash = self::allocatedShare($cash['book_minor'], $prior, $amount, $remittance->amount_minor);
        $cashMinor = self::allocatedShare($cash['minor'], $prior, $amount, $remittance->amount_minor);
        if ($bookCash <= 0 || $cashMinor <= 0) {
            throw new DomainException('The allocation must represent a positive cash amount in both currencies.');
        }

        return ['items' => $allocated, 'totals' => [
            'cash_minor' => $cashMinor, 'cash_currency' => $cash['currency'], 'book_cash_minor' => $bookCash, 'deduction_minor' => $amount,
            'rate_base_minor' => self::allocatedShare($remittance->base_amount_minor, $prior, $amount, $remittance->amount_minor),
        ]];
    }

    public static function allocatedShare(int $amount, int $prior, int $added, int $total): int
    {
        return Money::proportion($amount, $prior + $added, $total) - Money::proportion($amount, $prior, $total);
    }

    private function postJournal(Company $company, User $actor, WithholdingRemittanceReturn $record, WithholdingRemittance $remittance): int
    {
        if ($record->deduction_minor !== null) {
            return $this->postAllocatedJournal($company, $actor, $record, $remittance);
        }
        $cash = $this->originalCash($company, $remittance);
        if (! $cash || $cash['currency'] !== $record->cash_currency || $cash['minor'] !== $record->cash_minor
            || $remittance->journal->reversal()->where('status', 'posted')->exists()) {
            throw new DomainException('The original remittance journal does not support this confirmed cash return.');
        }
        $this->assertCashAccount($company, $record->cash_account_id, $record->cash_currency);
        $lines = $remittance->journal->lines->map(fn ($line) => [
            'account_id' => $line->account_id === $remittance->cash_account_id ? $record->cash_account_id : $line->account_id,
            'debit_minor' => SupportedMinor::amount($line->credit_minor), 'credit_minor' => SupportedMinor::amount($line->debit_minor),
            'memo' => $line->account_id === $remittance->cash_account_id ? 'Returned remittance cash' : 'Reverse recorded remittance',
        ] + FinancialDimensions::recorded($line))->all();
        $movements = $cash['currency'] === $company->base_currency ? [] :
            [$record->cash_account_id => ['currency' => $record->cash_currency, 'amount_minor' => $record->cash_minor]];
        $expected = array_map(fn ($line) => $line + (isset($movements[$line['account_id']]) ? [
            'native_currency' => $record->cash_currency, 'native_amount_minor' => $record->cash_minor,
        ] : []), $lines);

        return $this->journals->post($company->id, $record->returned_on->toDateString(), 'Withholding remittance return · '.$record->evidence_reference,
            $lines, self::SOURCE, $record->id, $actor->id, [
                'corrects_journal_id' => $remittance->journal->id,
                'cash_fx_minor' => SupportedMinor::difference($cash['book_minor'], $remittance->base_amount_minor),
            ], $movements, NativeBankLedger::bookedAmounts($expected))->id;
    }

    private function postAllocatedJournal(Company $company, User $actor, WithholdingRemittanceReturn $record, WithholdingRemittance $remittance): int
    {
        $saved = DB::table('withholding_remittance_return_items')->where('return_id', $record->id)->orderBy('remittance_item_id')->lockForUpdate()->get();
        $selection = $saved->mapWithKeys(fn ($row) => [$row->remittance_item_id => Money::toDecimal($row->amount_minor)])->all();
        $plan = $this->plan($company, $remittance, $record->returned_on->toDateString(), $selection);
        if ($plan['totals'] !== $record->only(array_keys($plan['totals']))
            || array_column($plan['items'], 'base_amount_minor') !== $saved->pluck('base_amount_minor')->map(SupportedMinor::amount(...))->all()) {
            throw new DomainException('The receipt changed after review was requested. Decline this request and prepare it again.');
        }
        $this->assertCashAccount($company, $record->cash_account_id, $record->cash_currency);
        $lines = [['account_id' => $record->cash_account_id, 'debit_minor' => $record->book_cash_minor, 'credit_minor' => 0, 'memo' => 'Returned remittance cash']];
        $groups = collect($plan['items'])->groupBy('account_id');
        foreach ($groups as $account => $items) {
            $credit = SupportedMinor::sum($items->pluck('base_amount_minor'));
            if ($credit > 0) {
                $lines[] = ['account_id' => $account, 'credit_minor' => $credit, 'debit_minor' => 0, 'memo' => 'Restore supplier withholding payable'];
            }
        }
        $difference = SupportedMinor::difference($record->book_cash_minor, SupportedMinor::sum(array_column($plan['items'], 'base_amount_minor')));
        if ($difference !== 0) {
            $lines[] = ['account_id' => app(NativeBankLedger::class)->fxAccount($company->id)->id,
                'credit_minor' => max(0, $difference), 'debit_minor' => max(0, -$difference), 'memo' => 'Reverse realized withholding settlement FX'];
        }
        $movements = $record->cash_currency === $company->base_currency ? [] :
            [$record->cash_account_id => ['currency' => $record->cash_currency, 'amount_minor' => $record->cash_minor]];
        $expected = array_map(fn ($line) => $line + (isset($movements[$line['account_id']]) ? [
            'native_currency' => $record->cash_currency, 'native_amount_minor' => $record->cash_minor,
        ] : []), $lines);

        return $this->journals->post($company->id, $record->returned_on->toDateString(), 'Withholding remittance return · '.$record->evidence_reference,
            $lines, self::SOURCE, $record->id, $actor->id, ['corrects_journal_id' => $remittance->journal->id,
                'cash_fx_minor' => SupportedMinor::difference($record->book_cash_minor, $record->rate_base_minor)],
            $movements, NativeBankLedger::bookedAmounts($expected))->id;
    }

    private function assertCashAccount(Company $company, int $id, string $currency): void
    {
        $cash = Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])->find($id);
        if (! $cash) {
            throw new DomainException('Choose the active company cash or bank account that received the confirmed return.');
        }
        $profiles = BankAccount::forLedger($company->id, $id)->get();
        if (($currency !== $company->base_currency && ($profiles->count() !== 1 || ! $profiles->first()?->active))
            || $profiles->contains(fn (BankAccount $bank) => $bank->currency !== $currency)) {
            throw new DomainException('Choose a receiving ledger that uses the original cash currency.');
        }
    }

    private function record(WithholdingRemittanceReturn $record, User $actor): void
    {
        $this->audit->record('tax.withholding.return_'.$record->status, $record, after: $record->only([
            'status', 'remittance_id', 'journal_entry_id', 'evidence_reference', 'returned_on', 'cash_currency', 'cash_minor', 'deduction_minor',
        ]), companyId: $record->company_id, userId: $actor->id);
    }
}

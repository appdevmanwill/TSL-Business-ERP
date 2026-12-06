<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CompanyLease;
use App\Models\LeasePayment;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class LeasePayments
{
    public function __construct(private LeaseAccounting $leases, private JournalService $journals, private AuditService $audit) {}

    public function prepare(Company $company, CompanyLease $lease, User $actor, array $input): LeasePayment
    {
        $this->leases->authorize($company, $actor, 'payments.prepare', $lease);
        $data = validator($input, [
            'cash_account_id' => 'required|integer|min:1',
            'paid_on' => 'required|date_format:Y-m-d',
            'reference' => 'required|string|min:3|max:160',
            'amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'confirmed' => 'required|accepted',
        ])->validate();
        $amount = Money::fromDecimal($data['amount']);

        return DB::transaction(function () use ($company, $lease, $actor, $data, $amount) {
            $lease = $this->leases->lock($company, $lease);
            $this->assertDate($company, $lease, $data['paid_on']);
            $this->bank($company, $data['cash_account_id']);
            if ($lease->payments()->where('status', 'pending')->exists()) {
                throw new DomainException('Review the lease payment already awaiting a decision.');
            }
            $allocations = $this->allocate($lease, $data['paid_on'], $amount);
            $payment = $lease->payments()->create([
                'company_id' => $company->id,
                'cash_account_id' => $data['cash_account_id'], 'paid_on' => $data['paid_on'], 'reference' => $data['reference'],
                'amount_minor' => $amount, 'cash_interest_minor' => SupportedMinor::sum(array_column($allocations, 'cash_interest_minor')),
                'prepared_by' => $actor->id, 'status' => 'pending',
            ]);
            $payment->allocations()->createMany($allocations);
            $this->audit->record('lease.payment_submitted', $lease, after: ['payment_id' => $payment->id, 'amount_minor' => $amount],
                companyId: $company->id, userId: $actor->id);

            return $payment;
        }, 3);
    }

    public function review(Company $company, CompanyLease $lease, LeasePayment $payment, User $actor, array $input): void
    {
        $this->leases->authorize($company, $actor, 'payments.post', $lease);
        abort_unless($payment->company_lease_id === $lease->id, 404);
        $data = LeaseAccounting::decision($input);
        DB::transaction(function () use ($company, $lease, $payment, $actor, $data) {
            $lease = $this->leases->lock($company, $lease);
            $payment = $lease->payments()->lockForUpdate()->findOrFail($payment->id);
            LeaseAccounting::assertReviewer($payment->status, $payment->prepared_by, $actor);
            $posted = $data['decision'] === 'approve';
            $journal = $receipt = null;
            if ($posted) {
                $date = $payment->paid_on->toDateString();
                $this->assertDate($company, $lease, $date);
                app(PeriodLockService::class)->assertOpen($company->id, $date);
                $cash = $this->bank($company, $payment->cash_account_id, lock: true);
                $receipt = hash('sha256', $company->id.'|'.$cash->id.'|'.mb_strtolower(trim($payment->reference)));
                if (LeasePayment::where('confirmed_receipt_key', $receipt)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('This recorded bank reference is already used for a lease payment on this ledger.');
                }
                $expected = $this->allocate($lease, $date, $payment->amount_minor);
                $saved = $payment->allocations()->orderBy('id')->get()->map(fn ($row) => [
                    'lease_period_id' => (int) $row->lease_period_id, 'amount_minor' => $row->amount_minor,
                    'cash_interest_minor' => $row->cash_interest_minor,
                ])->all();
                if ($expected !== $saved || SupportedMinor::sum(array_column($saved, 'cash_interest_minor')) !== $payment->cash_interest_minor) {
                    throw new DomainException('The due amounts changed. Decline the pending payment and prepare it again.');
                }
                if ($lease->accrued_interest_minor < $this->leases->interestAt($lease, $date)
                    || SupportedMinor::sum([$lease->initial_liability_minor, $lease->accrued_interest_minor, -$lease->paid_minor]) < $payment->amount_minor) {
                    throw new DomainException('Post lease interest through the payment date before releasing this payment.');
                }
                $journal = $this->journals->post($company->id, $date, 'Settle lease: '.$lease->name, [
                    LeaseAccounting::line($lease->liability_account_id, $payment->amount_minor),
                    LeaseAccounting::line($cash->id, -$payment->amount_minor),
                ], LeaseAccounting::PAYMENT, $payment->id, $actor->id, [
                    'lease_cash_interest_minor' => $payment->cash_interest_minor, 'lease_interest_cash_class' => $lease->interest_cash_class,
                ]);
                foreach ($saved as $item) {
                    $lease->periods()->whereKey($item['lease_period_id'])->increment('paid_minor', $item['amount_minor']);
                }
                $lease->update(['paid_minor' => SupportedMinor::sum([$lease->paid_minor, $payment->amount_minor])]);
            }
            $payment->update(['status' => $posted ? 'posted' : 'declined', 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
                'review_reference' => $data['review_reference'], 'journal_entry_id' => $journal?->id, 'confirmed_receipt_key' => $receipt]);
            $this->audit->record('lease.payment_reviewed', $lease, after: ['payment_id' => $payment->id, 'status' => $payment->status,
                'journal_entry_id' => $journal?->id], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function allocate(CompanyLease $lease, string $date, int $minor): array
    {
        if ($minor <= 0) {
            throw new DomainException('Enter a positive recorded payment.');
        }
        $allocations = [];
        foreach ($lease->periods()->where('due_on', '<=', $date)->whereColumn('paid_minor', '<', 'payment_minor')->orderBy('due_on')->get() as $row) {
            $applied = min($minor, $row->payment_minor - $row->paid_minor);
            $interest = min($applied, max(0, $row->cash_interest_minor - $row->paid_minor));
            $allocations[] = ['lease_period_id' => $row->id, 'amount_minor' => $applied, 'cash_interest_minor' => $interest];
            $minor -= $applied;
            if ($minor === 0) {
                return $allocations;
            }
        }

        throw new DomainException('The amount exceeds the unpaid scheduled instalments due by the payment date.');
    }

    private function assertDate(Company $company, CompanyLease $lease, string $date): void
    {
        $this->leases->assertCurrency($company, $lease);
        $latest = $lease->payments()->where('status', 'posted')->max('paid_on');
        if ($lease->status !== 'active' || $date < $lease->commences_on->toDateString() || $date > $company->localNow()->toDateString()
            || ($latest && $date < $latest)) {
            throw new DomainException('Use a payment date from commencement through today and on or after the last recorded lease payment.');
        }
    }

    private function bank(Company $company, int $id, bool $lock = false): Account
    {
        $account = Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')->where('normal_balance', 'debit')
            ->whereIn('subtype', ['cash', 'bank'])->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
        if (! $account || BankAccount::forLedger($company->id, $id)->where(fn ($profile) => $profile
            ->where('currency', '<>', $company->base_currency)->orWhere('active', false))->exists()) {
            throw new DomainException('Choose an active cash or functional-currency bank ledger.');
        }

        return $account;
    }
}

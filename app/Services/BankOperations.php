<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use DomainException;
use Illuminate\Support\Facades\DB;

final class BankOperations
{
    public function __construct(
        private PeriodLockService $periods,
        private NativeBankLedger $native,
        private JournalService $journals,
        private BankCarryingReplay $carrying,
    ) {}

    public function transfer(Company $company, string $date, int $sourceId, int $destinationId, int $sent, int $received, ?int $conversionValue, string $reference, int $actorId): JournalEntry
    {
        if ($date > $company->localNow()->toDateString()) {
            throw new DomainException('Use the actual transfer date through today.');
        }
        if ($sourceId === $destinationId || $sent <= 0 || $received <= 0 || trim($reference) === '') {
            throw new DomainException('Choose two different banks, enter both transfer amounts and record a reference.');
        }
        SupportedMinor::amount($sent);
        SupportedMinor::amount($received);

        return DB::transaction(function () use ($company, $date, $sourceId, $destinationId, $sent, $received, $conversionValue, $reference, $actorId) {
            $this->periods->assertOpen($company->id, $date);
            $banks = BankAccount::lockDedicated($company->id, [$sourceId, $destinationId]);
            $from = $banks[$sourceId];
            $to = $banks[$destinationId];
            $sameCurrency = $from->currency === $to->currency;
            if ($sameCurrency && $sent !== $received) {
                throw new DomainException('Use the same principal on both sides of a same-currency transfer. Record fees separately.');
            }
            $functionalValue = match (true) {
                $from->currency === $company->base_currency => $sent,
                $to->currency === $company->base_currency => $received,
                $sameCurrency => $this->carryingValue($from, $date, $sent),
                default => $conversionValue,
            };
            if ($functionalValue === null || $functionalValue <= 0) {
                throw new DomainException('This transfer needs a positive functional value. For two different foreign currencies, enter the verified value from the conversion evidence.');
            }
            if ($conversionValue !== null && ($sameCurrency || $from->currency === $company->base_currency || $to->currency === $company->base_currency)) {
                throw new DomainException('The functional value for these accounts is calculated from the transfer amounts and carrying value.');
            }

            return $this->journals->post($company->id, $date, 'Bank transfer · '.trim($reference), [
                $this->line($from->ledger_account_id, -$functionalValue, NativeBankLedger::TRANSFER_PRINCIPAL),
                $this->line($to->ledger_account_id, $functionalValue, NativeBankLedger::TRANSFER_PRINCIPAL),
            ], 'bank_transfer', userId: $actorId,
                meta: ['from_bank_id' => $from->id, 'to_bank_id' => $to->id, 'from_currency' => $from->currency,
                    'to_currency' => $to->currency, 'sent_minor' => $sent, 'received_minor' => $received,
                    'functional_value_minor' => $functionalValue, 'reference' => trim($reference), 'same_currency' => $sameCurrency],
                bankMovements: [
                    $from->ledger_account_id => ['currency' => $from->currency, 'amount_minor' => -$sent],
                    $to->ledger_account_id => ['currency' => $to->currency, 'amount_minor' => $received],
                ]);
        }, 3);
    }

    public function valuationPreview(Company $company, BankAccount $bank, string $date, bool $lock = false): array
    {
        if ($bank->company_id !== $company->id || $bank->currency === $company->base_currency) {
            throw new DomainException('Choose a dedicated foreign-currency bank for revaluation.');
        }
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('ends_on', $date)
            ->where('status', 'open')->whereIn('fiscal_year_id', FiscalYear::where('company_id', $company->id)->where('status', 'open')->select('id'))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $period || $date > $company->localNow()->toDateString()) {
            throw new DomainException('Select the end date of an open accounting period through today.');
        }

        return $this->closingValue($company, $bank, $date, $this->native->position($bank, $date, $lock), $lock);
    }

    public function closingValue(Company $company, BankAccount $bank, string $date, array $position, bool $lock): array
    {
        $this->native->assertKnownPosition($position);
        $rate = CurrencyRate::where('company_id', $company->id)->where('currency', $bank->currency)
            ->where('base_currency', $company->base_currency)->where('active', true)->whereDate('effective_date', $date)
            ->latest('id')->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $rate) {
            throw new DomainException('Record a verified exchange rate dated '.$date.' in Currency & Exchange Rates.');
        }
        $closing = Money::baseAmount($position['native'], $rate->rate);
        if ($position['native'] > 0 && $closing === 0) {
            throw new DomainException('The closing value rounds to zero in the functional currency. Check the rate.');
        }

        $preview = ['rate_id' => $rate->id, 'rate' => $rate->rate, 'source' => $rate->description,
            'native_minor' => $position['native'], 'carrying_minor' => $position['functional'], 'closing_minor' => $closing,
            'difference_minor' => SupportedMinor::difference($closing, $position['functional'])];
        if ($preview['difference_minor'] !== 0) {
            $plan = $this->carrying->plan($company, $bank, $date, $preview['difference_minor'], $lock);
            if ($plan !== null) {
                $preview['carrying_plan'] = $plan;
            }
        }

        return $preview + ['revision' => hash('sha256', json_encode([$company->id, $bank->id, $date, $preview], JSON_THROW_ON_ERROR))];
    }

    public function revalue(Company $company, int $bankId, string $date, string $revision, int $actorId): ?JournalEntry
    {
        return DB::transaction(function () use ($company, $bankId, $date, $revision, $actorId) {
            $this->periods->assertOpen($company->id, $date);
            $this->carrying->lockScope($company);
            $bank = BankAccount::lockDedicated($company->id, [$bankId])[$bankId];
            $preview = $this->valuationPreview($company, $bank, $date, lock: true);
            $difference = $preview['difference_minor'];
            if (! hash_equals($preview['revision'], $revision)) {
                throw new DomainException('The balance or closing rate changed. Reload and review the revaluation again.');
            }
            if ($difference === 0) {
                return null;
            }
            if (isset($preview['carrying_plan'])) {
                return $this->carrying->postApproved($company, $bank, $date, $preview, $actorId);
            }
            $fx = $this->native->fxAccount($company->id);

            return $this->journals->post($company->id, $date, 'Bank revaluation · '.mb_substr($bank->name, 0, 220), [
                $this->line($bank->ledger_account_id, $difference, 'Closing carrying value adjustment'),
                $this->line($fx->id, -$difference, $difference > 0 ? 'Unrealized bank FX gain' : 'Unrealized bank FX loss'),
            ], 'bank_revaluation', userId: $actorId, meta: $preview + ['bank_id' => $bankId, 'currency' => $bank->currency],
                bankMovements: [$bank->ledger_account_id => ['currency' => $bank->currency, 'amount_minor' => 0]]);
        }, 3);
    }

    private function carryingValue(BankAccount $bank, string $date, int $sent): int
    {
        $position = $this->native->verifiedPosition($bank, $date, lock: true);
        if ($position['native'] < $sent) {
            throw new DomainException('The verified foreign-bank balance does not cover this transfer.');
        }

        return Money::proportion($position['functional'], $sent, $position['native']);
    }

    private function line(int $accountId, int $balance, string $memo): array
    {
        return ['account_id' => $accountId, 'debit_minor' => max($balance, 0), 'credit_minor' => max(-$balance, 0), 'memo' => $memo];
    }
}

<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class BankAccount extends Model
{
    public const LEDGER_CLAIMED = 'This ledger is already linked to a bank profile. Choose a different ledger account.';

    protected $fillable = ['company_id', 'ledger_account_id', 'name', 'bank_name', 'account_number', 'currency', 'active'];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'ledger_opened_on' => 'date:Y-m-d'];
    }

    public function ledgerAccount()
    {
        return $this->belongsTo(Account::class);
    }

    public function scopeForLedger(Builder $query, int $companyId, int $ledgerId): Builder
    {
        return $query->where('company_id', $companyId)->where('ledger_account_id', $ledgerId);
    }

    public static function availableLedgers(int $companyId): Builder
    {
        return Account::where('company_id', $companyId)->where('active', true)->where('type', 'asset')
            ->whereIn('subtype', ['bank', 'cash'])->whereNotIn('id', self::where('company_id', $companyId)->select('ledger_account_id'))
            ->whereNotIn('id', BankLedgerCutover::where('company_id', $companyId)->where('status', 'approved')->select('source_account_id'))
            ->orderBy('code');
    }

    public static function profilesWithLedger(int $companyId): Collection
    {
        $profiles = self::where('company_id', $companyId)->orderBy('id')
            ->with(['ledgerAccount' => fn ($ledger) => $ledger->where('company_id', $companyId)->select('id', 'company_id', 'code', 'name', 'type', 'subtype', 'active')])->get();
        $assigned = $profiles->countBy('ledger_account_id');

        return $profiles->each(function (self $profile) use ($assigned) {
            $profile->setAttribute('shared_ledger', $assigned[$profile->ledger_account_id] > 1);
            $profile->setAttribute('ledger_label', $profile->ledgerAccount ? $profile->ledgerAccount->code.' · '.$profile->ledgerAccount->name : null);
        });
    }

    /** Resolve assignments inside a transaction, locking cash ledgers before their bank profiles. */
    public static function lockDedicated(int $companyId, array $ids): Collection
    {
        $ledgerIds = self::where('company_id', $companyId)->whereIn('id', $ids)->pluck('ledger_account_id');
        $ledgers = Account::where('company_id', $companyId)->whereIn('id', $ledgerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $profiles = self::where('company_id', $companyId)->whereIn('ledger_account_id', $ledgerIds)
            ->orderBy('ledger_account_id')->orderBy('id')->lockForUpdate()->get();
        $claims = $profiles->countBy('ledger_account_id');
        $selected = $profiles->whereIn('id', $ids)->keyBy('id');
        if ($selected->count() !== count($ids)) {
            throw new DomainException('Choose available bank profiles in the active company.');
        }
        foreach ($selected as $bank) {
            $bank->setRelation('ledgerAccount', $ledgers->get($bank->ledger_account_id));
            if ($blocker = $bank->reconciliationBlocker($claims[$bank->ledger_account_id] > 1)) {
                throw new DomainException($blocker);
            }
        }

        return $selected;
    }

    public function reconciliationBlocker(bool $shared): ?string
    {
        if ($shared) {
            return 'This ledger is shared by multiple bank profiles. Review a dedicated mapping and its opening balance before reconciling.';
        }
        if (! $this->active) {
            return 'This bank profile is inactive.';
        }
        if (! $this->validLedger($this->ledgerAccount)) {
            return 'This bank profile needs an active company cash or bank ledger.';
        }
        return null;
    }

    public function save(array $options = [])
    {
        if ($this->exists && $this->isDirty(['company_id', 'ledger_account_id', 'currency', 'ledger_opened_on'])) {
            throw new DomainException('An existing bank ledger link requires a reviewed cutover before it can change.');
        }
        if ($this->exists && ! ($this->isDirty('active') && $this->active)) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options) {
            $ledger = Account::where('company_id', $this->company_id)->lockForUpdate()->find($this->ledger_account_id);
            if (! $this->validLedger($ledger, requireActive: $this->active)) {
                throw new DomainException('Choose an eligible company cash or bank ledger account.');
            }
            $other = self::forLedger($this->company_id, $this->ledger_account_id)
                ->when($this->exists, fn ($profiles) => $profiles->whereKeyNot($this->getKey()))->lockForUpdate()->first(['id']);
            if ($other) {
                throw new DomainException(self::LEDGER_CLAIMED);
            }
            if (BankLedgerCutover::where('company_id', $this->company_id)->where('status', 'approved')
                ->where('source_account_id', $ledger->id)->sharedLock()->first(['id'])) {
                throw new DomainException('The original shared ledger is retained for cash history. Choose a different bank ledger.');
            }

            return parent::save($options);
        }, 3);
    }

    private function validLedger(?Account $ledger, bool $requireActive = true): bool
    {
        return $ledger && (int) $ledger->company_id === (int) $this->company_id
            && $ledger->type === 'asset' && in_array($ledger->subtype, ['bank', 'cash'], true)
            && (! $requireActive || $ledger->active);
    }
}

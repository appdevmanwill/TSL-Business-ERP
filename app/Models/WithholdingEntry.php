<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class WithholdingEntry extends Model
{
    protected $fillable = [
        'company_id', 'payment_allocation_id', 'withholding_rule_id', 'withholding_remittance_id', 'account_id',
        'direction', 'authority', 'currency', 'deducted_on', 'basis_minor', 'amount_minor', 'base_amount_minor',
        'exchange_rate', 'evidence_reference', 'rule_snapshot',
    ];

    protected function casts(): array
    {
        return ['deducted_on' => 'date:Y-m-d', 'exchange_rate' => 'decimal:8', 'rule_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $entry) {
            if ($entry->getOriginal('withholding_remittance_id') !== null
                || $entry->direction !== 'payment' || ! $entry->withholding_remittance_id
                || array_diff(array_keys($entry->getDirty()), ['withholding_remittance_id', 'updated_at'])) {
                throw new DomainException('Posted withholding evidence is immutable.');
            }
        });
        self::deleting(fn () => throw new DomainException('Posted withholding evidence is immutable.'));
    }

    public function allocation()
    {
        return $this->belongsTo(PaymentAllocation::class, 'payment_allocation_id');
    }

    public function remittance()
    {
        return $this->belongsTo(WithholdingRemittance::class, 'withholding_remittance_id');
    }
}

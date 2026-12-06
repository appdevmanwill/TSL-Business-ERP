<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class WithholdingRemittance extends Model
{
    protected $fillable = [
        'company_id', 'cash_account_id', 'authority', 'evidence_reference', 'currency', 'exchange_rate',
        'amount_minor', 'base_amount_minor', 'remittance_date', 'posted_by',
    ];

    protected function casts(): array
    {
        return ['remittance_date' => 'date:Y-m-d', 'exchange_rate' => 'decimal:8'];
    }

    protected static function booted(): void
    {
        $reject = fn () => throw new DomainException('Posted remittances are immutable.');
        self::updating($reject);
        self::deleting($reject);
    }

    public function activeReturn(): HasOne
    {
        return $this->hasOne(WithholdingRemittanceReturn::class, 'claimed_remittance_id')->where('status', 'pending');
    }

    public function journal(): HasOne
    {
        return $this->hasOne(JournalEntry::class, 'source_id')->where('source_type', 'withholding_remittance')->where('status', 'posted');
    }

    public function latestReturn(): HasOne
    {
        return $this->hasOne(WithholdingRemittanceReturn::class, 'remittance_id')->latestOfMany();
    }
}

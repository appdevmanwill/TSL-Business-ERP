<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PayrollSettlement extends Model
{
    protected $fillable = ['company_id', 'bank_account_id', 'ledger_account_id', 'statement_id', 'claimed_statement_id',
        'returned_settlement_id', 'claimed_return_id', 'prepared_by', 'reviewed_by', 'journal_entry_id', 'liability', 'kind',
        'status', 'settled_on', 'recipient', 'bank_reference', 'reference_key', 'evidence_reference', 'review_note', 'amount_minor', 'reviewed_at',
        'bank_file_id', 'claimed_bank_file_id'];

    protected function casts(): array
    {
        return ['settled_on' => 'date:Y-m-d', 'amount_minor' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(PayrollSettlementLine::class);
    }

    public function beneficiaryReturns()
    {
        return $this->hasMany(PayrollBankReturnLine::class)->orderBy('payroll_line_id');
    }

    public function returns()
    {
        return $this->hasMany(self::class, 'returned_settlement_id')->where('kind', 'return');
    }

    public function bank()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }
}

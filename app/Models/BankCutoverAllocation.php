<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BankCutoverAllocation extends Model
{
    public $timestamps = false;

    protected $fillable = ['bank_ledger_cutover_id', 'bank_account_id', 'target_account_id', 'opening_balance_minor', 'statement_reference'];

    protected function casts(): array
    {
        return ['bank_account_id' => 'integer', 'target_account_id' => 'integer', 'opening_balance_minor' => 'integer'];
    }
}

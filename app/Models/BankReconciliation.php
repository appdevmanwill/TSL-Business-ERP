<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankReconciliation extends Model
{
    protected $fillable = ['bank_account_id', 'period_end', 'statement_balance_minor', 'ledger_balance_minor', 'difference_minor', 'status', 'completed_by', 'completed_at', 'currency'];

    protected function casts(): array
    {
        return ['period_end' => 'date:Y-m-d', 'completed_at' => 'datetime'];
    }
}

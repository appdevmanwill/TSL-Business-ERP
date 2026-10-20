<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankAccount extends Model
{
    protected $fillable = ['company_id', 'ledger_account_id', 'name', 'bank_name', 'account_number', 'currency', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}

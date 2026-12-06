<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PayrollBankLayout extends Model
{
    protected $fillable = ['company_id', 'bank_account_id', 'active_bank_id', 'configured_by', 'reference', 'with_header', 'columns'];

    protected function casts(): array
    {
        return ['with_header' => 'boolean', 'columns' => 'array'];
    }

    public function bank()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }
}

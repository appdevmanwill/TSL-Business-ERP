<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankTransaction extends Model
{
    protected $fillable = ['bank_account_id', 'transaction_date', 'description', 'reference', 'amount_minor', 'currency', 'source', 'source_hash', 'status', 'matched_type', 'matched_id', 'metadata'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date:Y-m-d', 'metadata' => 'array'];
    }
}

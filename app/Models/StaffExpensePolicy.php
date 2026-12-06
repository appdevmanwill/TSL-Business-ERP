<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StaffExpensePolicy extends Model
{
    protected $fillable = ['company_id', 'advance_account_id', 'approved_by', 'reference'];

    public function advanceAccount()
    {
        return $this->belongsTo(Account::class, 'advance_account_id');
    }
}

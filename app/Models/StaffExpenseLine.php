<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StaffExpenseLine extends Model
{
    protected $fillable = ['account_id', 'description', 'amount_minor'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SoftwareAmortisation extends Model
{
    protected $fillable = ['posting_on', 'amount_minor', 'journal_entry_id'];

    protected function casts(): array
    {
        return ['posting_on' => 'date:Y-m-d', 'amount_minor' => 'integer'];
    }
}

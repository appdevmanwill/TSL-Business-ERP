<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ContractAmendmentLine extends Model
{
    protected $fillable = ['contract_obligation_id', 'operation', 'description', 'method', 'basis',
        'before_price_minor', 'before_earned_minor', 'earned_bps', 'price_minor'];
}

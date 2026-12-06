<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ContractObligation extends Model
{
    protected $fillable = ['description', 'method', 'basis', 'price_minor', 'earned_bps', 'earned_minor', 'closed_on'];

    protected function casts(): array
    {
        return ['closed_on' => 'date:Y-m-d'];
    }
}

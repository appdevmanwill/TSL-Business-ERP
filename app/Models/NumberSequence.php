<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NumberSequence extends Model
{
    protected $fillable = ['company_id', 'key', 'prefix', 'next_number', 'padding'];
}

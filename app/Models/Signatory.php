<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Signatory extends Model
{
    protected $fillable = ['company_id', 'name', 'title', 'signature_path', 'active', 'authorized_user_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}

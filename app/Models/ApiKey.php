<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiKey extends Model
{
    protected $fillable = ['company_id', 'name', 'prefix', 'token_hash', 'abilities', 'last_used_at', 'expires_at', 'active'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['abilities' => 'array', 'last_used_at' => 'datetime', 'expires_at' => 'datetime', 'active' => 'boolean'];
    }
}

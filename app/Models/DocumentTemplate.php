<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved layout revision. Editing creates another version, preserving history. */
class DocumentTemplate extends Model
{
    protected $fillable = ['company_id', 'name', 'version', 'schema', 'active'];

    protected function casts(): array
    {
        return ['schema' => 'array', 'active' => 'boolean', 'version' => 'integer'];
    }
}

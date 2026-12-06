<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntakeItem extends Model
{
    protected $fillable = ['identity_sha256', 'amount_sha256', 'company_id', 'source_id', 'row_number', 'mode', 'status', 'included', 'fields', 'warnings', 'duplicates', 'revision', 'target_type', 'target_id', 'reviewed_by', 'reviewed_at'];

    protected $hidden = ['path', 'identity_sha256', 'amount_sha256'];

    protected function casts(): array
    {
        return ['included' => 'boolean', 'fields' => 'array', 'warnings' => 'array', 'duplicates' => 'array', 'revision' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function source()
    {
        return $this->belongsTo(IntakeSource::class, 'source_id');
    }
}

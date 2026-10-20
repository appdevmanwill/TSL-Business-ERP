<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MigrationJob extends Model
{
    protected $fillable = ['uuid', 'company_id', 'name', 'status', 'source_type', 'source_filename', 'source_path', 'source_sha256', 'detected_periods', 'summary', 'created_by', 'approved_at', 'approved_by'];

    protected function casts(): array
    {
        return ['detected_periods' => 'array', 'summary' => 'array', 'approved_at' => 'datetime'];
    }

    public function items()
    {
        return $this->hasMany(MigrationItem::class);
    }
}

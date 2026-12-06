<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntakeSource extends Model
{
    protected $fillable = ['batch_uuid', 'company_id', 'created_by', 'original_name', 'path', 'sha256', 'mime', 'size', 'method', 'text_preview', 'warnings'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['warnings' => 'array'];
    }

    public function source()
    {
        return $this->belongsTo(IntakeSource::class, 'source_id');
    }
}

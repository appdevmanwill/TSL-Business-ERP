<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortabilityArtifact extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['path', 'sha256'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'report' => 'array', 'expires_at' => 'datetime', 'bytes' => 'integer'];
    }
}

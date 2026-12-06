<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentRevision extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['snapshot', 'pdf_base64', 'request_key', 'request_sha256'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'created_at' => 'datetime', 'revision_number' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \DomainException('Archived document revisions cannot be changed.'));
        static::deleting(fn () => throw new \DomainException('Archived document revisions cannot be deleted.'));
    }
}

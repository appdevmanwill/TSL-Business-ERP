<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentRecoveryDraft extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'company_id', 'user_id', 'document_id', 'type', 'payload', 'revision', 'document_revision', 'consumed_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'revision' => 'integer', 'document_revision' => 'integer', 'consumed_at' => 'datetime'];
    }
}

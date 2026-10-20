<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MigrationItem extends Model
{
    protected $fillable = ['migration_job_id', 'source_section', 'source_location', 'source_label', 'detected_type', 'period', 'debit_minor', 'credit_minor', 'mapped_account_id', 'confidence', 'validation_status', 'provenance'];

    protected function casts(): array
    {
        return ['confidence' => 'decimal:4', 'provenance' => 'array'];
    }

    public function mappedAccount()
    {
        return $this->belongsTo(Account::class, 'mapped_account_id');
    }

    public function migrationJob()
    {
        return $this->belongsTo(MigrationJob::class);
    }
}

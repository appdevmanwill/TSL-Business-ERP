<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class DeferredTaxItem extends Model
{
    protected $fillable = ['source_account_id', 'source_offset_account_id', 'code', 'description', 'authority', 'kind',
        'attribution', 'book_minor', 'tax_basis_minor', 'rate_percent', 'difference_minor', 'recognized_basis_minor',
        'asset_minor', 'liability_minor', 'unrecognized_minor', 'basis_reference', 'recognition_reference', 'exception'];

    protected function casts(): array
    {
        return ['rate_percent' => 'decimal:6', 'book_minor' => 'int', 'tax_basis_minor' => 'int', 'difference_minor' => 'int',
            'recognized_basis_minor' => 'int', 'asset_minor' => 'int', 'liability_minor' => 'int', 'unrecognized_minor' => 'int', 'exception' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::updating(fn () => throw new DomainException('A reviewed deferred tax schedule item is immutable.'));
        self::deleting(fn () => throw new DomainException('Deferred tax schedule items cannot be deleted.'));
    }
}

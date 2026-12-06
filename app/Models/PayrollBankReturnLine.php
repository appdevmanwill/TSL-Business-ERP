<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class PayrollBankReturnLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['payroll_line_id', 'amount_minor'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        self::updating(fn () => throw new DomainException('Payroll bank return allocations are retained as prepared.'));
        self::deleting(fn () => throw new DomainException('Payroll bank return allocations cannot be deleted.'));
    }
}

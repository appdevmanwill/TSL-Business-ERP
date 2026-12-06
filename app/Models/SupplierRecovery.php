<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SupplierRecovery extends Model
{
    protected $fillable = ['company_id', 'policy_id', 'business_document_id', 'contact_id', 'currency', 'amount_minor', 'base_amount_minor',
        'remaining_minor', 'base_remaining_minor'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'base_amount_minor' => 'integer', 'remaining_minor' => 'integer', 'base_remaining_minor' => 'integer'];
    }

    public function credit(): BelongsTo
    {
        return $this->belongsTo(BusinessDocument::class, 'business_document_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(SupplierRecoverySettlement::class);
    }
}

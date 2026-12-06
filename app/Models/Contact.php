<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    protected $fillable = ['company_id', 'type', 'name', 'email', 'phone', 'address', 'tax_id', 'registration_number',
        'entity_type', 'currency', 'payment_terms_days', 'credit_limit_minor', 'metadata'];

    protected $hidden = ['registration_number', 'entity_type'];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function documents()
    {
        return $this->hasMany(BusinessDocument::class);
    }
}

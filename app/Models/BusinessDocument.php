<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessDocument extends Model
{
    protected $fillable = ['company_id', 'contact_id', 'project_id', 'type', 'number', 'status', 'issue_date', 'due_date', 'currency', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'balance_minor', 'reference', 'notes', 'terms', 'source_document_id', 'created_by', 'posted_by', 'posted_at', 'metadata'];

    protected function casts(): array
    {
        return ['issue_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'posted_at' => 'datetime', 'exchange_rate' => 'decimal:8', 'metadata' => 'array'];
    }

    public function lines()
    {
        return $this->hasMany(BusinessDocumentLine::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function allocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}

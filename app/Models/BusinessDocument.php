<?php

namespace App\Models;

use App\Services\FinancialDimensions;
use Illuminate\Database\Eloquent\Model;

class BusinessDocument extends Model
{
    protected $attributes = ['revision_number' => 1, 'revision_requires_signer' => false];

    protected $fillable = ['company_id', 'contact_id', 'project_id', 'service_contract_id', 'type', 'number', 'status', 'issue_date', 'due_date',
        'currency', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'balance_minor', 'reference', 'notes', 'terms',
        'source_document_id', 'converted_from_document_id', 'created_by', 'posted_by', 'posted_at', 'metadata',
        'customer_snapshot', 'presentation', 'presentation_snapshot', 'signature_confirmation', 'revision_number', 'revision_requires_signer',
        'department_id', 'cost_centre_id', 'cost_code_id'];

    protected function casts(): array
    {
        return ['revision_number' => 'integer', 'revision_requires_signer' => 'boolean', 'issue_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'posted_at' => 'datetime', 'exchange_rate' => 'decimal:8',
            'metadata' => 'array', 'customer_snapshot' => 'array', 'presentation' => 'array', 'presentation_snapshot' => 'array', 'signature_confirmation' => 'array'];
    }

    public function lines()
    {
        return $this->hasMany(BusinessDocumentLine::class)->orderBy('id');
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

    public function convertedFrom()
    {
        return $this->belongsTo(self::class, 'converted_from_document_id');
    }

    public function convertedInvoice()
    {
        return $this->hasOne(self::class, 'converted_from_document_id');
    }

    /** Content revision, including line identities, detects concurrent edits within one clock second. */
    public function draftRevision(): string
    {
        $attributes = $this->getAttributes();
        unset($attributes['draft_revision']);
        if (! isset($attributes['service_contract_id'])) {
            unset($attributes['service_contract_id']);
        }
        $attributes = array_diff_key($attributes, array_flip(FinancialDimensions::FIELDS)) + FinancialDimensions::recorded($this);
        ksort($attributes);
        $lines = $this->lines()->get()->map(function ($line) {
            $attributes = $line->getAttributes();
            if (! isset($attributes['product_id'])) {
                unset($attributes['product_id'], $attributes['sku_snapshot']);
            }
            if (! isset($attributes['source_line_id'])) {
                unset($attributes['source_line_id']);
            }
            ksort($attributes);

            return $attributes;
        })->all();

        return hash('sha256', json_encode([$attributes, $lines], JSON_THROW_ON_ERROR));
    }
}

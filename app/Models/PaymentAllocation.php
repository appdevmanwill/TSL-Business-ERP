<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentAllocation extends Model
{
    protected $fillable = ['payment_id', 'business_document_id', 'document_amount_minor', 'payment_amount_minor', 'base_allocated_minor', 'fx_gain_loss_minor', 'withholding_minor'];

    public function document()
    {
        return $this->belongsTo(BusinessDocument::class, 'business_document_id');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}

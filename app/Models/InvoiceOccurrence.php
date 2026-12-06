<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InvoiceOccurrence extends Model
{
    protected $fillable = ['business_document_id', 'actor_id', 'scheduled_on', 'kind', 'note'];

    protected function casts(): array
    {
        return ['scheduled_on' => 'date:Y-m-d'];
    }

    public function document()
    {
        return $this->belongsTo(BusinessDocument::class, 'business_document_id');
    }
}

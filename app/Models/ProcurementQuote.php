<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ProcurementQuote extends Model
{
    protected $fillable = ['company_id', 'procurement_rfq_id', 'supplier_id', 'created_by', 'reference', 'quoted_on', 'valid_until',
        'delivery_on', 'currency', 'exchange_rate', 'total_minor', 'base_total_minor', 'terms'];

    protected function casts(): array
    {
        return ['quoted_on' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d', 'delivery_on' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8', 'total_minor' => 'integer', 'base_total_minor' => 'integer'];
    }

    public function lines()
    {
        return $this->hasMany(ProcurementQuoteLine::class)->orderBy('procurement_rfq_line_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Contact::class, 'supplier_id');
    }

    public function rfq()
    {
        return $this->belongsTo(ProcurementRfq::class, 'procurement_rfq_id');
    }

    public function requisition()
    {
        return $this->hasOne(PurchaseRequest::class, 'procurement_quote_id');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function canView(User $actor): bool
    {
        return $this->rfq->canView($actor);
    }

    public function canAttachEvidence(User $actor): bool
    {
        return $this->created_by === $actor->id && $actor->hasPermission($this->company_id, 'procurement.request')
            && $actor->hasPermission($this->company_id, 'procurement.view');
    }

    public function hasExpired(string $date): bool
    {
        return $this->valid_until && $this->valid_until->toDateString() < $date;
    }

    public function referenceKey(): string
    {
        return $this->supplier_id.':'.mb_strtolower($this->reference);
    }
}

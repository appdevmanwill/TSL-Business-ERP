<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class InventoryNrvReview extends Model
{
    public const AMOUNTS = ['quantity_units', 'gross_minor', 'selling_price_minor', 'completion_cost_minor', 'selling_cost_minor',
        'prior_allowance_minor', 'allowance_minor', 'write_down_minor', 'reversal_minor'];

    protected $fillable = [
        'company_id', 'product_id', 'inventory_valuation_id', 'prepared_by', 'reviewed_by', 'assessed_on', 'status',
        'claim', 'basis_sha256', 'reference', 'review_reference', 'reviewed_at', 'serial_number', ...self::AMOUNTS,
    ];

    protected $hidden = ['claim', 'basis_sha256'];

    protected function casts(): array
    {
        return array_fill_keys(self::AMOUNTS, 'integer') + ['assessed_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime'];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    protected static function booted(): void
    {
        self::updating(function (self $review) {
            if ($review->getOriginal('status') !== 'pending' || ! in_array($review->status, ['posted', 'declined'], true)
                || array_diff(array_keys($review->getDirty()), ['status', 'claim', 'reviewed_by', 'reviewed_at', 'review_reference', 'inventory_valuation_id', 'updated_at'])) {
                throw new DomainException('Inventory NRV evidence may only record its final decision.');
            }
        });
        self::deleting(fn () => throw new DomainException('Inventory NRV evidence cannot be deleted.'));
    }
}

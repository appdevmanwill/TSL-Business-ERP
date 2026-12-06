<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InventoryAccountingPolicy extends Model
{
    protected $fillable = ['company_id', 'method', 'effective_on', 'inventory_account_id', 'receipts_account_id', 'dispatched_account_id',
        'cost_of_sales_account_id', 'variance_account_id', 'reference', 'activated_by'];

    public const ACCOUNTS = ['inventory_account_id', 'receipts_account_id', 'dispatched_account_id', 'cost_of_sales_account_id', 'variance_account_id'];

    public const SPECIFIC = 'specific_identification';

    protected function casts(): array
    {
        return array_fill_keys(self::ACCOUNTS, 'integer') + ['company_id' => 'integer'];
    }

    public static function forCompany(int $companyId, bool $lock = false): ?self
    {
        return self::where('company_id', $companyId)->when($lock, fn ($query) => $query->sharedLock())->first();
    }

    public function methodFor(int $productId): string
    {
        return Product::where('company_id', $this->company_id)->whereKey($productId)->where('specific_costing', true)->exists()
            ? self::SPECIFIC : $this->method;
    }
}

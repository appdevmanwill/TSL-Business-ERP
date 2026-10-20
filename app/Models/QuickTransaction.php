<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuickTransaction extends Model
{
    protected $fillable = ['company_id', 'contact_id', 'project_id', 'cash_account_id', 'category_account_id', 'tax_code_id', 'transaction_no', 'type', 'transaction_date', 'currency', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'description', 'reference', 'status', 'created_by', 'posted_at', 'metadata'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date:Y-m-d', 'exchange_rate' => 'decimal:8', 'posted_at' => 'datetime', 'metadata' => 'array'];
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function categoryAccount()
    {
        return $this->belongsTo(Account::class, 'category_account_id');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}

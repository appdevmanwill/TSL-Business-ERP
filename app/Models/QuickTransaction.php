<?php

namespace App\Models;

use App\Services\FinancialDimensions;
use Illuminate\Database\Eloquent\Model;

class QuickTransaction extends Model
{
    protected $fillable = ['company_id', 'contact_id', 'project_id', 'cash_account_id', 'category_account_id', 'tax_code_id', 'transaction_no',
        'type', 'transaction_date', 'currency', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'description', 'reference', 'status',
        'created_by', 'posted_at', 'metadata', 'department_id', 'cost_centre_id', 'cost_code_id'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date:Y-m-d', 'exchange_rate' => 'decimal:8', 'posted_at' => 'datetime', 'metadata' => 'array'];
    }

    public function revision(bool $lockEvidence = false): string
    {
        $version = ['values' => array_diff_key($this->getAttributes(), array_flip(FinancialDimensions::FIELDS)) + FinancialDimensions::recorded($this)];
        if ($this->status === 'draft') {
            $evidence = $this->attachments()->orderBy('id');
            $files = $this->relationLoaded('attachments') && ! $lockEvidence
                ? $this->attachments
                : ($lockEvidence ? $evidence->sharedLock() : $evidence)->get(['id', 'sha256']);
            $version['evidence'] = $files->sortBy('id')->pluck('sha256', 'id')->all();
        }

        return hash('sha256', json_encode($version, JSON_THROW_ON_ERROR));
    }

    public function canAttachEvidence(User $actor): bool
    {
        return $actor->hasPermission($this->company_id, 'transactions.post')
            || ($this->status === 'draft'
                && (int) $this->created_by === $actor->id
                && $actor->hasPermission($this->company_id, 'transactions.view')
                && $actor->hasPermission($this->company_id, 'transactions.prepare'));
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function categoryAccount()
    {
        return $this->belongsTo(Account::class, 'category_account_id');
    }

    public function cashAccount()
    {
        return $this->belongsTo(Account::class, 'cash_account_id');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}

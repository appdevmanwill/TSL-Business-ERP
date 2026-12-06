<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StaffExpense extends Model
{
    protected $fillable = [
        'company_id', 'advance_id', 'correction_of_id', 'project_id', 'department_id', 'cost_centre_id', 'cost_code_id',
        'advance_account_id', 'cash_account_id', 'journal_entry_id', 'created_by', 'reviewed_by', 'posted_by',
        'number', 'kind', 'status', 'currency', 'occurred_on', 'posted_on', 'amount_minor', 'applied_minor',
        'cash_change_minor', 'purpose', 'review_note', 'cash_reference', 'submitted_at', 'reviewed_at', 'posted_at',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'applied_minor' => 'integer', 'cash_change_minor' => 'integer',
            'advance_account_id' => 'integer',
            'occurred_on' => 'date:Y-m-d', 'posted_on' => 'date:Y-m-d', 'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(StaffExpenseLine::class)->orderBy('id');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function settlements()
    {
        return $this->hasMany(self::class, 'advance_id');
    }

    public function corrections()
    {
        return $this->hasMany(self::class, 'correction_of_id');
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function poster()
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public static function canSeeRegister(User $actor, int $companyId): bool
    {
        return $actor->hasPermission($companyId, 'staff_expenses.review') || $actor->hasPermission($companyId, 'staff_expenses.post');
    }

    public function canView(User $actor): bool
    {
        return $actor->hasPermission($this->company_id, 'staff_expenses.view')
            && ($actor->id === $this->created_by || ($this->submitted_at && (self::canSeeRegister($actor, $this->company_id)
                || ($this->correction_of_id && self::where('company_id', $this->company_id)->whereKey($this->correction_of_id)
                    ->where('created_by', $actor->id)->exists()))));
    }

    public function canAttachEvidence(User $actor): bool
    {
        return $this->status === 'draft' && $actor->id === $this->created_by
            && $actor->hasPermission($this->company_id, 'staff_expenses.submit');
    }
}

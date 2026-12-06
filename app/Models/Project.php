<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    protected $fillable = ['company_id', 'contact_id', 'manager_id', 'code', 'name', 'description', 'status', 'currency', 'budget_minor', 'contract_value_minor', 'budget_exchange_rate', 'starts_on', 'ends_on', 'completed_on', 'notes', 'budget_mode', 'budget_policy_reference', 'terms_locked'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'completed_on' => 'date:Y-m-d', 'budget_exchange_rate' => 'decimal:8', 'terms_locked' => 'boolean'];
    }

    public function termsAreLocked(): bool
    {
        return $this->terms_locked || $this->status !== 'draft';
    }

    public function changeOrders()
    {
        return $this->hasMany(ProjectChangeOrder::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}

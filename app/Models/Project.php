<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    protected $fillable = ['company_id', 'contact_id', 'code', 'name', 'status', 'currency', 'budget_minor', 'contract_value_minor', 'starts_on', 'ends_on', 'notes'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}

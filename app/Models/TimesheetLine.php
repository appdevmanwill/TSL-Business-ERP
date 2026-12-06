<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TimesheetLine extends Model
{
    protected $fillable = ['project_id', 'cost_code_id', 'minutes', 'activity', 'labour_allocation_id'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function costCode()
    {
        return $this->belongsTo(CostCode::class);
    }
}

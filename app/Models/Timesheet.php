<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Timesheet extends Model
{
    protected $fillable = ['company_id', 'user_id', 'reviewed_by', 'worked_on', 'active_day', 'status', 'review_note', 'reviewed_at'];

    protected function casts(): array
    {
        return ['worked_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(TimesheetLine::class)->orderBy('id');
    }

    public function worker()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

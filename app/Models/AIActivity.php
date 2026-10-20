<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AIActivity extends Model
{
    protected $table = 'ai_activity';

    protected $fillable = ['company_id', 'user_id', 'mode', 'task_type', 'model', 'provider', 'paid', 'status', 'request_meta', 'response_meta'];

    protected function casts(): array
    {
        return ['paid' => 'boolean', 'request_meta' => 'array', 'response_meta' => 'array'];
    }
}

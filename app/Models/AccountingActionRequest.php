<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AccountingActionRequest extends Model
{
    public const JOURNAL_REVERSAL = 'journal_reversal';

    public const TRANSACTION_REVERSAL = 'transaction_reversal';

    public const PERIOD_REOPEN = 'period_reopen';

    protected $fillable = [
        'company_id', 'action', 'target_id', 'requested_by', 'effective_date', 'reason',
        'snapshot', 'state_sha256', 'status', 'pending', 'resolved_by', 'resolved_at', 'resolution_note', 'result_id',
    ];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'effective_date' => 'date:Y-m-d', 'resolved_at' => 'datetime', 'pending' => 'boolean'];
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->company_id, $this->action, $this->target_id, $this->requested_by,
            $this->effective_date?->toDateString(), $this->reason, $this->state_sha256,
        ], JSON_THROW_ON_ERROR));
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalEntry extends Model
{
    public const REVERSIBLE_SOURCES = [null, 'manual_journal', 'bank_transfer'];

    protected $fillable = ['company_id', 'entry_no', 'entry_date', 'description', 'status', 'source_type', 'source_id', 'reverses_entry_id', 'created_by', 'posted_by', 'posted_at', 'metadata'];

    protected static function booted(): void
    {
        static::updating(function (self $entry) {
            if ($entry->getOriginal('status') === 'posted') {
                throw new \DomainException('Posted journals are immutable; create a permitted reversal.');
            }
        });
        static::deleting(function (self $entry) {
            if ($entry->status === 'posted') {
                throw new \DomainException('Posted journals cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'posted_at' => 'datetime', 'metadata' => 'array'];
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    public function reversal()
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }
}

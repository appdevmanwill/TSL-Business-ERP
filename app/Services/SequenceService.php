<?php

namespace App\Services;

use App\Models\NumberSequence;
use Illuminate\Support\Facades\DB;

class SequenceService
{
    public function next(int $companyId, string $key, string $prefix): string
    {
        return DB::transaction(function () use ($companyId, $key, $prefix) {
            // A unique key and insert-ignore handle first-use races before locking the row.
            DB::table('number_sequences')->insertOrIgnore(['company_id' => $companyId, 'key' => $key, 'prefix' => $prefix, 'next_number' => 1, 'padding' => 6, 'created_at' => now(), 'updated_at' => now()]);
            $sequence = NumberSequence::where('company_id', $companyId)->where('key', $key)->lockForUpdate()->firstOrFail();
            $number = $sequence->next_number;
            $sequence->increment('next_number');

            return ($sequence->prefix ?? $prefix).str_pad((string) $number, $sequence->padding, '0', STR_PAD_LEFT);
        });
    }
}

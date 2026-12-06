<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_bank_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_settlement_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_line_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->unique(['payroll_settlement_id', 'payroll_line_id'], 'payroll_return_beneficiary_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('payroll_bank_return_lines')->exists() || DB::table('payroll_settlements as credits')->where('credits.kind', 'return')
            ->join('payroll_settlements as original', 'original.id', '=', 'credits.returned_settlement_id')
            ->where(fn ($query) => $query->whereColumn('credits.amount_minor', '<>', 'original.amount_minor')
                ->orWhere(fn ($posted) => $posted->where('credits.status', 'posted')->whereNull('credits.claimed_return_id')))->exists()) {
            throw new RuntimeException('Preserve posted payroll return allocations and retry history in a managed backup.');
        }

        Schema::dropIfExists('payroll_bank_return_lines');
    }
};

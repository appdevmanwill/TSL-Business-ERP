<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_match_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_transaction_id')->constrained(indexName: 'statement_match_transaction_fk')->restrictOnDelete();
            $table->foreignId('journal_line_id')->unique('statement_match_line_claim')
                ->constrained(indexName: 'statement_match_journal_line_fk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('bank_statement_match_lines')->exists()
            || DB::table('bank_transactions')->where('matched_type', 'journal_lines')->exists()) {
            throw new RuntimeException('Remove active grouped statement matches through Banking before rolling back.');
        }
        Schema::dropIfExists('bank_statement_match_lines');
    }
};

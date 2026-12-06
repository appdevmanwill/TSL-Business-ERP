<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_document_lines', function (Blueprint $table) {
            $table->foreignId('source_line_id')->nullable()->constrained('business_document_lines')->restrictOnDelete();
            $table->unique(['business_document_id', 'source_line_id'], 'document_credit_source_line_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('business_document_lines')->whereNotNull('source_line_id')->exists()
            || DB::table('business_documents')->where('metadata->document_adjustments->input->tax_mode', 'line')->exists()) {
            throw new RuntimeException('Preserve the recorded line VAT and credit history before rolling back.');
        }
        Schema::table('business_document_lines', function (Blueprint $table) {
            $table->dropUnique('document_credit_source_line_unique');
            $table->dropForeign(['source_line_id']);
        });
        Schema::table('business_document_lines', fn (Blueprint $table) => $table->dropColumn('source_line_id'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignId('purchase_bill_match_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('purchase_bill_match_order_id', 'journal_lines_matched_order');
        });
    }

    public function down(): void
    {
        if (DB::table('journal_lines')->whereNotNull('purchase_bill_match_order_id')->exists()) {
            throw new RuntimeException('Preserve posted supplier invoice order attribution in a managed backup.');
        }

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropIndex('journal_lines_matched_order');
            $table->dropConstrainedForeignId('purchase_bill_match_order_id');
        });
    }
};

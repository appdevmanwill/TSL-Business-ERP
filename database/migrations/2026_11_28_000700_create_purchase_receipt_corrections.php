<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_receipt_lines', fn (Blueprint $table) => $table->unsignedBigInteger('corrected_units')->default(0));
        Schema::create('purchase_receipt_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_receipt_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('quantity_units');
            $table->string('status', 20)->default('pending');
            $table->string('reference', 160);
            $table->string('reason', 500);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['purchase_receipt_line_id', 'status'], 'receipt_correction_line_state');
        });
    }

    public function down(): void
    {
        if (DB::table('purchase_receipt_corrections')->exists()) {
            throw new RuntimeException('Receipt correction history requires a coordinated database and application rollback.');
        }
        Schema::dropIfExists('purchase_receipt_corrections');
        Schema::table('purchase_receipt_lines', fn (Blueprint $table) => $table->dropColumn('corrected_units'));
    }
};

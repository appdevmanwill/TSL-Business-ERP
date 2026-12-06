<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_operations', fn (Blueprint $table) => $table->foreignId('source_receipt_operation_id')
            ->nullable()->constrained('inventory_operations')->restrictOnDelete());
        Schema::table('inventory_valuations', fn (Blueprint $table) => $table->unsignedBigInteger('receipt_relief_minor')->nullable());
        Schema::table('purchase_receipt_lines', fn (Blueprint $table) => $table->unsignedBigInteger('returned_units')->default(0));
    }

    public function down(): void
    {
        if (DB::table('inventory_operations')->where('kind', 'supplier_return')->exists()) {
            throw new RuntimeException('Supplier return history requires a coordinated database and application rollback.');
        }
        Schema::table('inventory_operations', fn (Blueprint $table) => $table->dropConstrainedForeignId('source_receipt_operation_id'));
        Schema::table('inventory_valuations', fn (Blueprint $table) => $table->dropColumn('receipt_relief_minor'));
        Schema::table('purchase_receipt_lines', fn (Blueprint $table) => $table->dropColumn('returned_units'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_operations', function (Blueprint $table) {
            $table->foreignId('supplier_bill_allocation_id')->nullable()->constrained('inventory_bill_allocations')->restrictOnDelete();
            $table->date('completed_on')->nullable();
        });
        Schema::table('business_documents', fn (Blueprint $table) => $table->foreignId('inventory_supplier_return_id')
            ->nullable()->constrained('inventory_operations')->restrictOnDelete());
    }

    public function down(): void
    {
        if (DB::table('inventory_operations')->where('kind', 'billed_supplier_return')->exists()) {
            throw new RuntimeException('Billed supplier return history requires a coordinated database and application rollback.');
        }
        Schema::table('business_documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('inventory_supplier_return_id'));
        Schema::table('inventory_operations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_bill_allocation_id');
            $table->dropColumn('completed_on');
        });
    }
};

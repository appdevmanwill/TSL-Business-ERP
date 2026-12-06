<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_bill_match_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_bill_match_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('gross_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('base_gross_minor');
            $table->bigInteger('base_tax_minor');
            $table->unique(['purchase_bill_match_id', 'purchase_order_id'], 'one_bill_allocation_per_purchase_order');
            $table->index(['company_id', 'purchase_order_id'], 'purchase_bill_order_company');
        });
    }

    public function down(): void
    {
        if (DB::table('purchase_bill_match_orders')->exists()) {
            throw new RuntimeException('Preserve recorded multi-order supplier invoices and their allocation history in a managed backup.');
        }

        Schema::dropIfExists('purchase_bill_match_orders');
    }
};

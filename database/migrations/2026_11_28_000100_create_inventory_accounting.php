<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_accounting_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('method', 24);
            $table->date('effective_on');
            foreach (['inventory', 'receipts', 'dispatched', 'cost_of_sales', 'variance'] as $account) {
                $table->foreignId($account.'_account_id')->constrained('accounts')->restrictOnDelete();
            }
            $table->string('reference', 240);
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('inventory_valuations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_operation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('offset_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->date('entry_date');
            $table->string('kind', 24);
            $table->bigInteger('quantity_units');
            $table->bigInteger('value_minor');
            $table->json('allocations')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'product_id', 'entry_date']);
        });
        Schema::create('inventory_cost_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_valuation_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->bigInteger('remaining_units');
            $table->bigInteger('remaining_minor');
        });
        Schema::create('inventory_bill_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_valuation_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_units');
            $table->bigInteger('cleared_minor');
            $table->unique(['business_document_id', 'inventory_valuation_id'], 'inventory_bill_valuation_unique');
        });
        Schema::create('inventory_dispatch_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inventory_valuation_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('business_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->bigInteger('cost_minor');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('inventory_operations', function (Blueprint $table) {
            $table->decimal('receipt_exchange_rate', 20, 8)->nullable();
            $table->bigInteger('adjustment_cost_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_dispatch_releases');
        Schema::dropIfExists('inventory_bill_allocations');
        Schema::dropIfExists('inventory_cost_lots');
        Schema::dropIfExists('inventory_valuations');
        Schema::dropIfExists('inventory_accounting_policies');
        Schema::table('inventory_operations', fn (Blueprint $table) => $table->dropColumn(['receipt_exchange_rate', 'adjustment_cost_minor']));
    }
};

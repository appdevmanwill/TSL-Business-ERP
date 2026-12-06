<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->boolean('specific_costing')->default(false));
        Schema::table('inventory_nrv_reviews', fn (Blueprint $table) => $table->string('serial_number', 120)->nullable());
        Schema::create('inventory_identified_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('origin_valuation_id')->constrained('inventory_valuations', indexName: 'identified_unit_origin_fk')->restrictOnDelete();
            $table->string('serial_number', 120);
            $table->string('serial_key', 64);
            $table->bigInteger('remaining_units');
            $table->bigInteger('remaining_minor');
            $table->bigInteger('remaining_allowance_minor')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'serial_key'], 'identified_product_serial_unique');
            $table->index(['company_id', 'product_id', 'remaining_units'], 'identified_available_units');
        });
        Schema::create('inventory_identified_amounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inventory_valuation_id')->constrained(indexName: 'identified_amount_valuation_fk')->restrictOnDelete();
            $table->foreignId('inventory_identified_unit_id')->constrained(indexName: 'identified_amount_unit_fk')->restrictOnDelete();
            $table->bigInteger('quantity_units');
            $table->bigInteger('value_minor');
            $table->bigInteger('allowance_minor')->default(0);
            $table->timestamps();
            $table->unique(['inventory_valuation_id', 'inventory_identified_unit_id'], 'identified_valuation_unit_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('products')->where('specific_costing', true)->exists() || DB::table('inventory_identified_amounts')->exists()) {
            throw new RuntimeException('Keep approved individual costing and its valuation history when rolling back.');
        }
        Schema::dropIfExists('inventory_identified_amounts');
        Schema::dropIfExists('inventory_identified_units');
        Schema::table('inventory_nrv_reviews', fn (Blueprint $table) => $table->dropColumn('serial_number'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('specific_costing'));
    }
};

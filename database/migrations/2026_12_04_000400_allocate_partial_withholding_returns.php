<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withholding_remittance_items', function (Blueprint $table) {
            $table->bigInteger('amount_minor')->nullable();
            $table->bigInteger('base_amount_minor')->nullable();
        });
        Schema::table('withholding_remittance_returns', function (Blueprint $table) {
            $table->bigInteger('deduction_minor')->nullable();
            $table->bigInteger('rate_base_minor')->nullable();
            $table->bigInteger('book_cash_minor')->nullable();
        });
        Schema::create('withholding_remittance_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_id')->constrained('withholding_remittance_returns', indexName: 'wht_return_item_return_fk')->restrictOnDelete();
            $table->foreignId('remittance_item_id')->constrained('withholding_remittance_items', indexName: 'wht_return_item_original_fk')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->bigInteger('base_amount_minor');
            $table->unique(['return_id', 'remittance_item_id'], 'wht_return_item_pair');
        });
    }

    public function down(): void
    {
        if (DB::table('withholding_remittance_return_items')->exists() || DB::table('withholding_remittance_items')->whereNotNull('amount_minor')->exists()) {
            throw new RuntimeException('Keep recorded withholding cash allocations when rolling back.');
        }
        Schema::dropIfExists('withholding_remittance_return_items');
        Schema::table('withholding_remittance_returns', function (Blueprint $table) {
            $table->dropColumn(['deduction_minor', 'rate_base_minor', 'book_cash_minor']);
        });
        Schema::table('withholding_remittance_items', function (Blueprint $table) {
            $table->dropColumn(['amount_minor', 'base_amount_minor']);
        });
    }
};

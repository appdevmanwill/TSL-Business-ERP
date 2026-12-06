<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_valuations', fn (Blueprint $table) => $table->bigInteger('allowance_minor')->default(0));
        Schema::table('inventory_cost_lots', fn (Blueprint $table) => $table->unsignedBigInteger('remaining_allowance_minor')->default(0));
        Schema::create('inventory_nrv_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_valuation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('assessed_on');
            $table->string('status', 12);
            $table->string('claim', 64)->nullable()->unique();
            $table->string('basis_sha256', 64);
            $table->string('reference', 240);
            $table->string('review_reference', 500)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            foreach (['quantity_units', 'gross_minor', 'selling_price_minor', 'completion_cost_minor', 'selling_cost_minor',
                'prior_allowance_minor', 'allowance_minor', 'write_down_minor', 'reversal_minor'] as $key) {
                $table->unsignedBigInteger($key);
            }
            $table->timestamps();
            $table->index(['company_id', 'assessed_on', 'status']);
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_nrv_reviews')->exists() || DB::table('inventory_valuations')->where('allowance_minor', '<>', 0)->exists()) {
            throw new RuntimeException('Preserve inventory NRV reviews and related valuation history in a managed backup.');
        }

        Schema::dropIfExists('inventory_nrv_reviews');
        Schema::table('inventory_cost_lots', fn (Blueprint $table) => $table->dropColumn('remaining_allowance_minor'));
        Schema::table('inventory_valuations', fn (Blueprint $table) => $table->dropColumn('allowance_minor'));
    }
};

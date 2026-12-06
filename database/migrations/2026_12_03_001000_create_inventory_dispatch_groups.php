<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('number', 32);
            $table->unsignedSmallInteger('item_count');
            $table->timestamps();
            $table->unique(['company_id', 'number']);
        });
        Schema::table('inventory_operations', function (Blueprint $table) {
            $table->foreignId('inventory_dispatch_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['inventory_dispatch_id', 'product_id'], 'dispatch_product_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_dispatches')->exists()) {
            throw new RuntimeException('Keep recorded dispatches and their stock history when rolling back.');
        }
        Schema::table('inventory_operations', function (Blueprint $table) {
            $table->dropForeign(['inventory_dispatch_id']);
            $table->dropUnique('dispatch_product_unique');
            $table->dropColumn('inventory_dispatch_id');
        });
        Schema::dropIfExists('inventory_dispatches');
    }
};

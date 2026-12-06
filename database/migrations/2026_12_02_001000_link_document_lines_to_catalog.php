<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_document_lines', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('sku_snapshot', 100)->nullable();
            $table->index(['business_document_id', 'product_id'], 'document_catalog_lines_index');
        });
    }

    public function down(): void
    {
        if (DB::table('business_document_lines')->whereNotNull('product_id')->exists()) {
            throw new RuntimeException('Preserve the recorded catalog links before rolling back.');
        }
        Schema::table('business_document_lines', function (Blueprint $table) {
            $table->dropIndex('document_catalog_lines_index');
            $table->dropForeign(['product_id']);
        });
        Schema::table('business_document_lines', fn (Blueprint $table) => $table->dropColumn(['product_id', 'sku_snapshot']));
    }
};

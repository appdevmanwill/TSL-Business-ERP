<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->foreignId('replaces_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('claimed_order_id')->nullable()->unique('purchase_request_amendment_claim')->constrained('purchase_orders')->restrictOnDelete();
            $table->string('amendment_reference', 160)->nullable();
            $table->string('amendment_basis', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('purchase_requests')->whereNotNull('replaces_order_id')->exists()) {
            throw new RuntimeException('Preserve purchase order amendment history and its issued terms in a managed backup.');
        }

        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropForeign(['replaces_order_id']);
            $table->dropForeign(['claimed_order_id']);
        });
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropUnique('purchase_request_amendment_claim');
            $table->dropColumn(['replaces_order_id', 'claimed_order_id', 'amendment_reference', 'amendment_basis']);
        });
    }
};

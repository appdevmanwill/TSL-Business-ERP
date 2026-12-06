<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', fn (Blueprint $table) => $table->boolean('repair_only')->default(false));
        Schema::table('inventory_operations', fn (Blueprint $table) => $table->foreignId('original_repair_id')
            ->nullable()->constrained('inventory_operations')->restrictOnDelete());
    }

    public function down(): void
    {
        if (DB::table('warehouses')->where('repair_only', true)->exists()
            || DB::table('inventory_operations')->whereIn('kind', ['repair_send', 'repair_return'])->exists()) {
            throw new RuntimeException('Keep recorded repair locations and stock history when rolling back.');
        }
        Schema::table('inventory_operations', fn (Blueprint $table) => $table->dropConstrainedForeignId('original_repair_id'));
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn('repair_only'));
    }
};

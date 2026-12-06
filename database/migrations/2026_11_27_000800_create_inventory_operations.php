<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('track_stock')->default(false);
            $table->boolean('track_serials')->default(false);
            $table->bigInteger('reorder_units')->default(0);
        });
        Schema::create('inventory_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('purchase_receipt_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('business_document_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('original_issue_id')->nullable()->constrained('inventory_operations')->restrictOnDelete();
            $table->string('number', 32);
            $table->string('kind', 24);
            $table->string('status', 16)->default('pending');
            $table->date('movement_date');
            $table->bigInteger('quantity_units');
            $table->string('reference', 160);
            $table->string('destination', 240)->nullable();
            $table->string('reason', 500);
            $table->json('item_snapshot');
            $table->json('serial_entries');
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status', 'id']);
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('inventory_operation_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_units')->nullable();
            $table->unique(['inventory_operation_id', 'warehouse_id'], 'stock_operation_warehouse_unique');
            $table->index(['company_id', 'product_id', 'warehouse_id', 'movement_date'], 'stock_quantity_warehouse_date');
        });
        Schema::create('inventory_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('last_operation_id')->constrained('inventory_operations')->restrictOnDelete();
            $table->string('serial_number', 120);
            $table->string('serial_key', 64);
            $table->string('license_reference', 160)->nullable();
            $table->date('warranty_until')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'product_id', 'serial_key'], 'serial_company_product_unique');
        });

        $permissions = ['inventory.view' => 'View inventory', 'inventory.manage' => 'Manage stock catalog and warehouses',
            'inventory.prepare' => 'Prepare stock movements', 'inventory.review' => 'Review stock movements'];
        foreach ($permissions as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'inventory', 'created_at' => now(), 'updated_at' => now()]);
        }
        $grants = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->chunkById(200, function ($roles) use ($grants) {
            DB::table('permission_role')->insertOrIgnore($roles->flatMap(fn ($role) => $grants->map(fn ($grant) => [
                'role_id' => $role->id, 'permission_id' => $grant,
            ]))->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_serials');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('stock_quantity_warehouse_date');
            $table->dropUnique('stock_operation_warehouse_unique');
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inventory_operation_id');
            $table->dropColumn('quantity_units');
        });
        Schema::dropIfExists('inventory_operations');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['track_stock', 'track_serials', 'reorder_units']));
        DB::table('permissions')->whereIn('slug', ['inventory.view', 'inventory.manage', 'inventory.prepare', 'inventory.review'])->delete();
    }
};

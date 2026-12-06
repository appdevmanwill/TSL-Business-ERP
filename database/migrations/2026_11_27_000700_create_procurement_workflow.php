<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('limit_minor');
            $table->timestamps();
            $table->unique(['company_id', 'role_id']);
        });
        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('number', 48);
            $table->date('requested_on');
            $table->string('purpose', 500);
            $table->string('currency', 3);
            $table->decimal('exchange_rate', 18, 8);
            $table->bigInteger('total_minor');
            $table->bigInteger('base_total_minor');
            $table->string('status', 16);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->bigInteger('review_limit_minor')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
        });
        Schema::create('purchase_request_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('tax_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('description', 400);
            $table->string('uom', 24)->nullable();
            $table->bigInteger('quantity_units');
            $table->bigInteger('unit_price_minor');
            $table->decimal('tax_rate', 10, 6)->default(0);
            $table->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_request_id')->unique()->constrained()->restrictOnDelete();
            $table->string('number', 48);
            $table->date('issued_on');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
        });
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->string('number', 48);
            $table->date('received_on');
            $table->string('reference', 160);
            $table->string('reference_key', 64);
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->unique(['purchase_order_id', 'reference_key']);
        });
        Schema::create('purchase_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_request_line_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_units');
            $table->timestamps();
            $table->unique(['purchase_receipt_id', 'purchase_request_line_id'], 'one_delivery_line_per_request');
        });
        Schema::create('purchase_bill_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_document_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('contacts')->restrictOnDelete();
            $table->string('invoice_reference', 160);
            $table->string('active_invoice_key', 64)->nullable();
            $table->date('supplier_invoice_date');
            $table->bigInteger('gross_minor');
            $table->bigInteger('base_gross_minor');
            $table->string('terms_digest', 64);
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'supplier_id', 'active_invoice_key'], 'purchase_bill_invoice_claim');
        });
        Schema::create('purchase_bill_match_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_bill_match_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_receipt_line_id')->constrained()->restrictOnDelete();
            $table->bigInteger('quantity_units');
            $table->timestamps();
            $table->unique(['purchase_bill_match_id', 'purchase_receipt_line_id'], 'one_match_per_receipt_line');
        });

        $verbs = ['view', 'request', 'approve', 'order', 'receive', 'match'];
        DB::table('permissions')->insertOrIgnore(array_map(fn ($verb) => [
            'slug' => 'procurement.'.$verb, 'name' => 'Procurement '.ucfirst($verb), 'module' => 'procurement',
            'created_at' => now(), 'updated_at' => now(),
        ], $verbs));
        $grants = DB::table('permissions')->whereIn('slug', array_map(fn ($verb) => 'procurement.'.$verb, $verbs))->pluck('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->orderBy('id')->chunkById(200, function ($roles) use ($grants) {
            DB::table('permission_role')->insertOrIgnore($roles->flatMap(fn ($role) => $grants->map(fn ($grant) => [
                'role_id' => $role->id, 'permission_id' => $grant,
            ]))->all());
        });
    }

    public function down(): void
    {
        foreach (['purchase_bill_match_lines', 'purchase_bill_matches', 'purchase_receipt_lines', 'purchase_receipts', 'purchase_orders',
            'purchase_request_lines', 'purchase_requests', 'purchase_limits'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

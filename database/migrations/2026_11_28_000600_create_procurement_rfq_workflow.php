<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_rfqs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('selected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('number', 80);
            $table->string('purpose', 500);
            $table->string('status', 20)->default('open');
            $table->date('requested_on');
            $table->date('responses_due_on')->nullable();
            $table->timestamp('selected_at')->nullable();
            $table->string('selection_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
        });
        Schema::create('procurement_rfq_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procurement_rfq_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('description', 400);
            $table->string('uom', 24)->nullable();
            $table->bigInteger('quantity_units');
            $table->timestamps();
        });
        Schema::create('procurement_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('procurement_rfq_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 160);
            $table->date('quoted_on');
            $table->date('valid_until')->nullable();
            $table->date('delivery_on')->nullable();
            $table->string('currency', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->bigInteger('total_minor');
            $table->bigInteger('base_total_minor');
            $table->string('terms', 1000)->nullable();
            $table->timestamps();
            $table->index(['procurement_rfq_id', 'supplier_id', 'id'], 'procurement_quote_supplier_history');
        });
        Schema::create('procurement_quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procurement_quote_id')->constrained()->cascadeOnDelete();
            $table->foreignId('procurement_rfq_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('tax_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('unit_price_minor');
            $table->decimal('tax_rate', 12, 6);
            $table->timestamps();
            $table->unique(['procurement_quote_id', 'procurement_rfq_line_id'], 'procurement_quote_one_rate_per_line');
        });
        Schema::table('procurement_rfqs', fn (Blueprint $table) => $table->foreignId('selected_quote_id')
            ->nullable()->constrained('procurement_quotes')->restrictOnDelete());
        Schema::table('purchase_requests', fn (Blueprint $table) => $table->foreignId('procurement_quote_id')
            ->nullable()->unique()->constrained()->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropForeign(['procurement_quote_id']);
            $table->dropUnique(['procurement_quote_id']);
            $table->dropColumn('procurement_quote_id');
        });
        Schema::table('procurement_rfqs', fn (Blueprint $table) => $table->dropConstrainedForeignId('selected_quote_id'));
        Schema::dropIfExists('procurement_quote_lines');
        Schema::dropIfExists('procurement_quotes');
        Schema::dropIfExists('procurement_rfq_lines');
        Schema::dropIfExists('procurement_rfqs');
    }
};

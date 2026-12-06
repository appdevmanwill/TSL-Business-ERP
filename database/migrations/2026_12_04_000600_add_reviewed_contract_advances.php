<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_contracts', function (Blueprint $table) {
            $table->bigInteger('advance_minor')->default(0);
        });
        Schema::create('contract_advance_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_contract_id')->constrained(indexName: 'contract_advance_agreement_fk')->restrictOnDelete();
            $table->foreignId('payment_id')->constrained(indexName: 'contract_advance_payment_fk')->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('contract_advance_reviews', indexName: 'contract_advance_parent_fk')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('business_documents', indexName: 'contract_advance_invoice_fk')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique('contract_advance_journal_uq')->constrained(indexName: 'contract_advance_journal_fk')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->date('posting_on');
            $table->bigInteger('amount_minor');
            $table->string('invoice_fingerprint', 64)->nullable();
            $table->boolean('before_billing')->default(false);
            $table->string('reference', 160);
            $table->string('reason', 500);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['payment_id', 'status'], 'contract_advance_payment_status');
            $table->index(['invoice_id', 'status'], 'contract_advance_invoice_status');
        });
        Schema::table('contract_movements', function (Blueprint $table) {
            $table->foreignId('advance_review_id')->nullable()->unique('contract_movement_advance_uq')
                ->constrained('contract_advance_reviews')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('contract_advance_reviews')->exists()) {
            throw new RuntimeException('Preserve recorded customer advance reviews and their journals when rolling back.');
        }
        Schema::table('contract_movements', function (Blueprint $table) {
            $table->dropForeign(['advance_review_id']);
            $table->dropUnique('contract_movement_advance_uq');
            $table->dropColumn('advance_review_id');
        });
        Schema::dropIfExists('contract_advance_reviews');
        Schema::table('service_contracts', function (Blueprint $table) {
            $table->dropColumn('advance_minor');
        });
    }
};

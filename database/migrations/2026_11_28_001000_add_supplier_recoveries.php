<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_recovery_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 160);
            $table->timestamps();
        });
        Schema::create('supplier_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('policy_id')->constrained('supplier_recovery_policies')->restrictOnDelete();
            $table->foreignId('business_document_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('base_amount_minor');
            $table->unsignedBigInteger('remaining_minor');
            $table->unsignedBigInteger('base_remaining_minor');
            $table->timestamps();
            $table->index(['company_id', 'remaining_minor']);
        });
        Schema::create('supplier_recovery_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_recovery_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('target_bill_id')->nullable()->constrained('business_documents')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->date('settled_on');
            $table->string('reference', 160);
            $table->string('reference_key', 64)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('target_minor');
            $table->decimal('exchange_rate', 20, 8)->nullable();
            $table->unsignedBigInteger('base_amount_minor');
            $table->unsignedBigInteger('target_base_minor');
            $table->string('review_sha256', 64);
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['supplier_recovery_id', 'reference_key'], 'supplier_recovery_settlement_reference');
            $table->unique(['company_id', 'bank_account_id', 'reference_key'], 'supplier_refund_bank_reference');
        });
    }

    public function down(): void
    {
        if (DB::table('supplier_recovery_policies')->exists()) {
            throw new RuntimeException('Supplier recovery configuration and history require a coordinated database and application rollback.');
        }
        Schema::dropIfExists('supplier_recovery_settlements');
        Schema::dropIfExists('supplier_recoveries');
        Schema::dropIfExists('supplier_recovery_policies');
    }
};

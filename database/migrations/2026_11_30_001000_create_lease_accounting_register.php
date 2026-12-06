<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_leases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('contacts')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('category', 16);
            $table->string('status', 12)->default('pending');
            $table->string('currency', 3);
            $table->string('reference', 160);
            $table->text('assessment');
            $table->string('discount_basis', 255);
            $table->decimal('discount_percent', 9, 6);
            $table->string('interest_cash_class', 10);
            $table->date('commences_on');
            $table->date('expires_on');
            foreach (['rou_account_id', 'contra_account_id', 'liability_account_id', 'interest_account_id', 'depreciation_account_id'] as $column) {
                $table->foreignId($column)->constrained('accounts')->restrictOnDelete();
            }
            $table->foreignId('clearing_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            foreach (['initial_liability_minor', 'rou_cost_minor', 'accrued_interest_minor', 'depreciation_minor', 'paid_minor'] as $column) {
                $table->unsignedBigInteger($column)->default(0);
            }
            $table->bigInteger('initial_adjustment_minor')->default(0);
            $table->date('accrued_through')->nullable();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reference', 500)->nullable();
            $table->foreignId('recognition_journal_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
        Schema::create('lease_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_lease_id')->constrained()->cascadeOnDelete();
            $table->date('due_on');
            foreach (['payment_minor', 'opening_minor', 'interest_minor', 'closing_minor', 'cash_interest_minor', 'paid_minor'] as $column) {
                $table->unsignedBigInteger($column)->default(0);
            }
            $table->timestamps();
            $table->unique(['company_lease_id', 'due_on']);
        });
        Schema::create('lease_initial_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_lease_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_line_id')->constrained('journal_lines')->restrictOnDelete();
            $table->foreignId('claimed_line_id')->nullable()->unique()->constrained('journal_lines')->restrictOnDelete();
            $table->date('incurred_on');
            $table->bigInteger('amount_minor');
            $table->timestamps();
            $table->unique(['company_lease_id', 'source_line_id']);
        });
        Schema::create('lease_accruals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_lease_id')->constrained()->cascadeOnDelete();
            $table->date('posting_on');
            $table->unsignedBigInteger('interest_minor');
            $table->unsignedBigInteger('depreciation_minor');
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['company_lease_id', 'posting_on']);
        });
        Schema::create('lease_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_lease_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_account_id')->constrained('accounts')->restrictOnDelete();
            $table->date('paid_on');
            $table->string('reference', 160);
            $table->string('status', 12)->default('pending');
            $table->string('confirmed_receipt_key', 64)->nullable()->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('cash_interest_minor');
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reference', 500)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_lease_id', 'status']);
        });
        Schema::create('lease_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lease_period_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('cash_interest_minor');
            $table->timestamps();
            $table->unique(['lease_payment_id', 'lease_period_id'], 'lease_payment_period_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('company_leases')->exists()) {
            throw new RuntimeException('Preserve the recorded lease terms and postings before rolling back.');
        }
        foreach (['lease_payment_allocations', 'lease_payments', 'lease_accruals', 'lease_initial_costs', 'lease_periods', 'company_leases'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

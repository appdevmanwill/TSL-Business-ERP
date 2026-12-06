<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('statement_id')->nullable()->constrained('bank_transactions')->restrictOnDelete();
            $table->foreignId('claimed_statement_id')->nullable()->unique()->constrained('bank_transactions')->restrictOnDelete();
            $table->foreignId('returned_settlement_id')->nullable()->constrained('payroll_settlements')->restrictOnDelete();
            $table->foreignId('claimed_return_id')->nullable()->unique()->constrained('payroll_settlements')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('liability', 16);
            $table->string('kind', 12);
            $table->string('status', 12);
            $table->date('settled_on');
            $table->string('recipient', 140);
            $table->string('bank_reference', 160);
            $table->string('reference_key', 64)->nullable();
            $table->string('evidence_reference', 200);
            $table->string('review_note', 500)->nullable();
            $table->bigInteger('amount_minor');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['bank_account_id', 'reference_key']);
            $table->index(['company_id', 'status', 'settled_on']);
        });
        Schema::create('payroll_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_settlement_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_run_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->bigInteger('balance_before_minor');
            $table->unique(['payroll_settlement_id', 'payroll_run_id'], 'payroll_settlement_run_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('payroll_settlements')->exists()) {
            throw new RuntimeException('Retain confirmed payroll bank evidence and liability settlements in a managed backup.');
        }
        Schema::dropIfExists('payroll_settlement_lines');
        Schema::dropIfExists('payroll_settlements');
    }
};

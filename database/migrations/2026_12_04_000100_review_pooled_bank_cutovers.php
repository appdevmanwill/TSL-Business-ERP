<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->date('ledger_opened_on')->nullable());
        Schema::create('bank_ledger_cutovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('pending_account_id')->nullable()->unique()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('effective_on');
            $table->string('currency', 3);
            $table->string('status', 16);
            $table->string('reference', 160);
            $table->bigInteger('pool_balance_minor');
            $table->bigInteger('retained_balance_minor');
            $table->string('retained_evidence', 200)->nullable();
            $table->string('review_digest', 64);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'source_account_id', 'status'], 'bank_cutover_source_status');
        });
        Schema::create('bank_cutover_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_ledger_cutover_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('target_account_id')->constrained('accounts')->restrictOnDelete();
            $table->bigInteger('opening_balance_minor');
            $table->string('statement_reference', 200);
            $table->unique(['bank_ledger_cutover_id', 'bank_account_id'], 'cutover_one_allocation_per_bank');
            $table->unique(['bank_ledger_cutover_id', 'target_account_id'], 'cutover_one_allocation_per_ledger');
        });
    }

    public function down(): void
    {
        if (DB::table('bank_ledger_cutovers')->exists() || DB::table('bank_accounts')->whereNotNull('ledger_opened_on')->exists()) {
            throw new RuntimeException('Keep the reviewed bank ledger history when rolling back.');
        }
        Schema::dropIfExists('bank_cutover_allocations');
        Schema::dropIfExists('bank_ledger_cutovers');
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn('ledger_opened_on'));
    }
};

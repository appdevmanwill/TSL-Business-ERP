<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withholding_remittance_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('remittance_id')->constrained('withholding_remittances', indexName: 'wht_item_remittance_fk')->restrictOnDelete();
            $table->foreignId('deduction_id')->constrained('withholding_entries', indexName: 'wht_item_deduction_fk')->restrictOnDelete();
            $table->unique(['remittance_id', 'deduction_id'], 'wht_remittance_deduction');
        });
        DB::table('withholding_remittance_items')->insertUsing(['remittance_id', 'deduction_id'],
            DB::table('withholding_entries')->whereNotNull('withholding_remittance_id')->select(['withholding_remittance_id', 'id']));

        Schema::create('withholding_remittance_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('remittance_id')->constrained('withholding_remittances', indexName: 'wht_return_remittance_fk')->restrictOnDelete();
            $table->foreignId('claimed_remittance_id')->nullable()->unique('wht_return_active_claim')
                ->constrained('withholding_remittances', indexName: 'wht_return_claim_fk')->restrictOnDelete();
            $table->foreignId('cash_account_id')->constrained('accounts', indexName: 'wht_return_cash_fk')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique('wht_return_journal')->constrained(indexName: 'wht_return_journal_fk')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('returned_on');
            $table->string('cash_currency', 3);
            $table->bigInteger('cash_minor');
            $table->string('evidence_reference', 160);
            $table->string('claimed_evidence_digest', 64)->nullable();
            $table->string('reason', 500);
            $table->string('status', 16);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'claimed_evidence_digest'], 'wht_return_unique_evidence');
            $table->index(['company_id', 'status', 'returned_on'], 'wht_return_date_status');
        });
    }

    public function down(): void
    {
        if (DB::table('withholding_remittance_returns')->exists()) {
            throw new RuntimeException('Keep reviewed remittance returns and their remittance history when rolling back.');
        }
        Schema::dropIfExists('withholding_remittance_returns');
        Schema::dropIfExists('withholding_remittance_items');
    }
};

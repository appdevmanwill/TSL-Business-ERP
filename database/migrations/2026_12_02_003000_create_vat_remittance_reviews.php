<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vat_remittance_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('claimed_journal_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('cash_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('receipt_key', 64)->nullable()->unique();
            $table->date('period_start');
            $table->date('paid_on');
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('authority', 100);
            $table->string('receipt_reference', 160);
            $table->string('status', 12);
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_reference', 500)->nullable();
            $table->timestamps();
            $table->unique('claimed_journal_id');
            $table->index(['company_id', 'period_start', 'status'], 'vat_reviews_company_period');
        });
    }

    public function down(): void
    {
        if (DB::table('vat_remittance_reviews')->exists()) {
            throw new RuntimeException('Preserve VAT remittance evidence and review history before rolling back.');
        }
        Schema::dropIfExists('vat_remittance_reviews');
    }
};

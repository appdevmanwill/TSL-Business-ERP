<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('current_tax_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('current_tax_posting_id')->constrained()->restrictOnDelete();
            $table->foreignId('corrects_id')->nullable()->constrained('current_tax_settlements')->restrictOnDelete();
            $table->foreignId('withholding_entry_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('offset_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('fx_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('settled_on');
            $table->string('kind', 8);
            $table->string('status', 12);
            $table->string('authority', 100);
            $table->string('reference', 160);
            $table->string('reference_key', 64)->nullable();
            $table->unique(['company_id', 'reference_key'], 'current_tax_settlements_reference');
            $table->string('source_currency', 3);
            $table->string('functional_currency', 3);
            $table->decimal('exchange_rate', 20, 8)->nullable();
            $table->unsignedBigInteger('source_minor');
            $table->unsignedBigInteger('source_base_minor');
            foreach (['cit', 'levy', 'top_up'] as $amount) {
                $table->unsignedBigInteger($amount.'_minor');
                $table->unsignedBigInteger($amount.'_base_minor');
            }
            $table->json('review_basis');
            $table->string('review_reference', 500)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['current_tax_posting_id', 'status', 'settled_on'], 'current_tax_settlements_posting');
            $table->index(['withholding_entry_id', 'status', 'settled_on'], 'current_tax_settlements_credit');
        });
    }

    public function down(): void
    {
        if (DB::table('current_tax_settlements')->exists()) {
            throw new RuntimeException('Preserve current-tax settlements and their review history before rolling back.');
        }
        Schema::dropIfExists('current_tax_settlements');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('current_tax_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tax_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('corrects_id')->nullable()->constrained('current_tax_postings')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            foreach (['expense', 'cit', 'levy', 'top_up'] as $account) {
                $table->foreignId($account.'_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            }
            $table->date('basis_start');
            $table->date('basis_end');
            $table->date('posting_on');
            $table->string('currency', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->unsignedBigInteger('cit_minor');
            $table->unsignedBigInteger('levy_minor');
            $table->unsignedBigInteger('top_up_minor');
            $table->unsignedBigInteger('cit_base_minor');
            $table->unsignedBigInteger('levy_base_minor');
            $table->unsignedBigInteger('top_up_base_minor');
            $table->string('status', 12);
            $table->string('snapshot_sha256', 64);
            $table->string('reference', 500);
            $table->string('review_reference', 500)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status', 'basis_start', 'basis_end'], 'current_tax_postings_basis');
        });
    }

    public function down(): void
    {
        if (DB::table('current_tax_postings')->exists()) {
            throw new RuntimeException('Preserve current-tax decisions and posted journal links before rolling back.');
        }
        Schema::dropIfExists('current_tax_postings');
    }
};

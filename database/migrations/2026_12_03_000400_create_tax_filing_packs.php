<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_filing_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tax_return_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supersedes_id')->nullable()->constrained('tax_filing_packs')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('authority', 100);
            $table->string('authority_key', 64);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('as_of');
            $table->longText('snapshot');
            $table->string('snapshot_sha256', 64);
            $table->string('status', 12);
            $table->string('reference', 500);
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_reference', 500)->nullable();
            $table->string('receipt_reference', 160)->nullable();
            $table->string('receipt_key', 64)->nullable()->unique();
            $table->date('receipt_date')->nullable();
            $table->dateTime('receipt_recorded_at')->nullable();
            $table->foreignId('receipt_recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'kind', 'period_start', 'period_end', 'status'], 'tax_filing_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('tax_filing_packs')->exists()) {
            throw new RuntimeException('Preserve tax filing workbooks and receipt history before rolling back.');
        }

        Schema::dropIfExists('tax_filing_packs');
    }
};

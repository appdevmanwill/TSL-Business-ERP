<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_accounting_policies', function (Blueprint $table) {
            $table->foreignId('fulfilment_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
        });
        Schema::create('contract_fulfilment_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_contract_id')->constrained(indexName: 'contract_fulfilment_agreement_fk')->restrictOnDelete();
            $table->foreignId('contract_obligation_id')->constrained(indexName: 'contract_fulfilment_obligation_fk')->restrictOnDelete();
            $table->foreignId('capitalisation_id')->nullable()->constrained('contract_fulfilment_reviews', indexName: 'contract_fulfilment_origin_fk')->restrictOnDelete();
            $table->foreignId('source_line_id')->constrained('journal_lines', indexName: 'contract_fulfilment_source_fk')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique('contract_fulfilment_journal')->constrained(indexName: 'contract_fulfilment_journal_fk')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('posting_on');
            $table->string('kind', 24);
            $table->string('status', 16);
            $table->string('reference', 160);
            $table->string('basis', 1000);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->bigInteger('input_minor')->nullable();
            $table->unsignedSmallInteger('transferred_bps');
            $table->bigInteger('before_minor');
            $table->bigInteger('carrying_minor');
            $table->bigInteger('unimpaired_minor');
            $table->index(['service_contract_id', 'posting_on', 'status'], 'contract_fulfilment_dated');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('contract_fulfilment_reviews')->exists() || DB::table('contract_accounting_policies')->whereNotNull('fulfilment_account_id')->exists()) {
            throw new RuntimeException('Keep recorded contract fulfilment reviews and dedicated accounts when rolling back.');
        }
        Schema::dropIfExists('contract_fulfilment_reviews');
        Schema::table('contract_accounting_policies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fulfilment_account_id');
        });
    }
};

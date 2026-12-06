<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_contracts', fn (Blueprint $table) => $table->foreignId('parent_contract_id')
            ->nullable()->constrained('service_contracts')->restrictOnDelete());
        Schema::table('contract_obligations', fn (Blueprint $table) => $table->date('closed_on')->nullable());
        Schema::create('contract_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('pending_contract_id')->nullable()->unique()->constrained('service_contracts')->restrictOnDelete();
            $table->foreignId('result_contract_id')->nullable()->constrained('service_contracts')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->string('reference', 160);
            $table->string('basis', 500);
            $table->date('effective_on');
            $table->date('ends_on')->nullable();
            $table->bigInteger('before_price_minor');
            $table->bigInteger('before_billed_minor');
            $table->bigInteger('before_earned_minor');
            $table->bigInteger('result_price_minor');
            $table->bigInteger('adjustment_minor');
            $table->string('review_digest', 64);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'service_contract_id', 'id'], 'contract_amendment_history');
        });
        Schema::create('contract_amendment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_amendment_id')->constrained()->restrictOnDelete();
            $table->foreignId('contract_obligation_id')->nullable()->constrained(indexName: 'amendment_line_obligation_fk')->restrictOnDelete();
            $table->string('operation', 12);
            $table->string('description', 240);
            $table->string('method', 16);
            $table->string('basis', 500);
            $table->bigInteger('before_price_minor')->nullable();
            $table->bigInteger('before_earned_minor')->nullable();
            $table->unsignedSmallInteger('earned_bps')->nullable();
            $table->bigInteger('price_minor');
            $table->timestamps();
        });
        Schema::table('contract_movements', fn (Blueprint $table) => $table->foreignId('contract_amendment_id')
            ->nullable()->unique()->constrained()->restrictOnDelete());
        Schema::table('business_documents', fn (Blueprint $table) => $table->foreignId('service_contract_id')
            ->nullable()->constrained()->restrictOnDelete());
    }

    public function down(): void
    {
        if (DB::table('contract_amendments')->exists() || DB::table('business_documents')->whereNotNull('service_contract_id')->exists()) {
            throw new RuntimeException('Keep contract amendment and billing attribution history when rolling back.');
        }
        Schema::table('business_documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('service_contract_id'));
        Schema::table('contract_movements', function (Blueprint $table) {
            $table->dropForeign(['contract_amendment_id']);
            $table->dropUnique(['contract_amendment_id']);
            $table->dropColumn('contract_amendment_id');
        });
        Schema::dropIfExists('contract_amendment_lines');
        Schema::dropIfExists('contract_amendments');
        Schema::table('contract_obligations', fn (Blueprint $table) => $table->dropColumn('closed_on'));
        Schema::table('service_contracts', fn (Blueprint $table) => $table->dropConstrainedForeignId('parent_contract_id'));
    }
};

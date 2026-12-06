<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('software_intangibles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('origin', 20);
            $table->string('status', 16)->default('pending');
            $table->string('reference', 160);
            $table->text('recognition_basis');
            $table->date('criteria_met_on')->nullable();
            $table->date('available_on');
            $table->unsignedSmallInteger('useful_life_months');
            $table->foreignId('asset_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('contra_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('wip_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->unsignedBigInteger('cost_minor');
            $table->unsignedBigInteger('amortised_minor')->default(0);
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reference', 500)->nullable();
            $table->foreignId('recognition_journal_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
        Schema::create('software_intangible_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('software_intangible_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_line_id')->constrained('journal_lines')->restrictOnDelete();
            $table->foreignId('claimed_line_id')->nullable()->unique()->constrained('journal_lines')->restrictOnDelete();
            $table->date('incurred_on');
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();
            $table->unique(['software_intangible_id', 'source_line_id'], 'software_intangible_source_unique');
        });
        Schema::create('software_amortisations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('software_intangible_id')->constrained()->cascadeOnDelete();
            $table->date('posting_on');
            $table->unsignedBigInteger('amount_minor');
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['software_intangible_id', 'posting_on']);
        });
    }

    public function down(): void
    {
        if (DB::table('software_intangibles')->exists()) {
            throw new RuntimeException('Preserve the software recognition and posting history before rolling back.');
        }
        Schema::dropIfExists('software_amortisations');
        Schema::dropIfExists('software_intangible_costs');
        Schema::dropIfExists('software_intangibles');
    }
};

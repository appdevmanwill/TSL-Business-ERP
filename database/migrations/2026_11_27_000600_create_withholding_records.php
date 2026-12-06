<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withholding_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('direction', 10);
            $table->string('code', 35);
            $table->string('name', 120);
            $table->string('authority', 100);
            $table->decimal('rate', 9, 8);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('policy_reference', 240);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'direction', 'code', 'effective_from'], 'wht_rule_version');
        });
        Schema::create('withholding_remittances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('authority', 100);
            $table->string('evidence_reference', 160);
            $table->string('currency', 3);
            $table->decimal('exchange_rate', 18, 8);
            $table->bigInteger('amount_minor');
            $table->bigInteger('base_amount_minor');
            $table->date('remittance_date');
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['company_id', 'authority', 'evidence_reference'], 'wht_remittance_reference');
            $table->timestamps();
        });
        Schema::create('withholding_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_allocation_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('withholding_rule_id')->constrained()->restrictOnDelete();
            $table->foreignId('withholding_remittance_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('direction', 10);
            $table->string('authority', 100);
            $table->string('currency', 3);
            $table->date('deducted_on');
            $table->bigInteger('basis_minor');
            $table->bigInteger('amount_minor');
            $table->bigInteger('base_amount_minor');
            $table->decimal('exchange_rate', 18, 8);
            $table->string('evidence_reference', 160);
            $table->json('rule_snapshot');
            $table->timestamps();
            $table->index(['company_id', 'direction', 'deducted_on'], 'wht_direction_date');
        });
        Schema::table('payment_allocations', function (Blueprint $table) {
            // A durable indicator for export/restore, including readers that only inspect allocations.
            $table->bigInteger('withholding_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_allocations', fn (Blueprint $table) => $table->dropColumn('withholding_minor'));
        Schema::dropIfExists('withholding_entries');
        Schema::dropIfExists('withholding_remittances');
        Schema::dropIfExists('withholding_rules');
    }
};

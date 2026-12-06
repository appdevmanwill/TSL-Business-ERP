<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SOURCES = ['business_documents', 'quick_transactions', 'purchase_requests'];

    public function up(): void
    {
        Schema::create('cost_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });
        foreach (self::SOURCES as $table) {
            Schema::table($table, function (Blueprint $columns) {
                $columns->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
                $columns->foreignId('cost_centre_id')->nullable()->constrained()->restrictOnDelete();
                $columns->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            });
        }
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::create('financial_budget_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('scope_key', 64);
            $table->unsignedInteger('version');
            $table->date('effective_on');
            $table->bigInteger('amount_minor');
            $table->string('reference', 240);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'scope_key', 'version'], 'company_budget_scope_version');
            $table->index(['company_id', 'fiscal_year_id', 'effective_on'], 'company_budget_year_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_budget_versions');
        Schema::table('journal_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('cost_code_id'));
        foreach (self::SOURCES as $table) {
            foreach (['department_id', 'cost_centre_id', 'cost_code_id'] as $field) {
                Schema::table($table, fn (Blueprint $columns) => $columns->dropConstrainedForeignId($field));
            }
        }
        Schema::dropIfExists('cost_codes');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_budget_locks', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
        });
        Schema::table('financial_budget_versions', fn (Blueprint $table) => $table->string('mode', 12)->default('off'));
        Schema::table('purchase_requests', fn (Blueprint $table) => $table->json('annual_budget_exceptions')->nullable());
    }

    public function down(): void
    {
        Schema::table('purchase_requests', fn (Blueprint $table) => $table->dropColumn('annual_budget_exceptions'));
        Schema::table('financial_budget_versions', fn (Blueprint $table) => $table->dropColumn('mode'));
        Schema::dropIfExists('annual_budget_locks');
    }
};

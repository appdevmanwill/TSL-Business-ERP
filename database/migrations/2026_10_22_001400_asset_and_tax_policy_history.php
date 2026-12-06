<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->string('code', 40);
            $t->string('name', 150);
            $t->unsignedInteger('version');
            $t->date('effective_from');
            $t->unsignedInteger('useful_life_months');
            $t->string('method', 30)->default('straight_line');
            $t->unsignedTinyInteger('tax_class')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'code', 'version']);
        });
        Schema::table('fixed_assets', function (Blueprint $t) {
            $t->string('currency', 3)->nullable();
            $t->decimal('exchange_rate', 20, 8)->default(1);
            $t->bigInteger('native_cost_minor')->nullable();
            $t->bigInteger('native_residual_minor')->nullable();
            $t->string('acquisition_mode', 30)->default('legacy_register');
            $t->foreignId('acquisition_line_id')->nullable()->constrained('journal_lines')->restrictOnDelete();
            $t->unique('acquisition_line_id');
            $t->json('policy_snapshot')->nullable();
            $t->timestamp('archived_at')->nullable();
        });
        Schema::table('tax_codes', function (Blueprint $t) {
            $t->date('effective_from')->nullable();
            $t->date('effective_to')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->string('usage', 12)->default('both');
        });
        Schema::table('tax_returns', function (Blueprint $t) {
            $t->uuid('calculation_uuid')->nullable()->unique();
            $t->string('policy_version', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tax_returns', fn (Blueprint $t) => $t->dropColumn(['calculation_uuid', 'policy_version']));
        Schema::table('tax_codes', fn (Blueprint $t) => $t->dropColumn(['effective_from', 'effective_to', 'version', 'usage']));
        Schema::table('fixed_assets', function (Blueprint $t) {
            $t->dropUnique(['acquisition_line_id']);
            $t->dropConstrainedForeignId('acquisition_line_id');
            $t->dropColumn(['currency', 'exchange_rate', 'native_cost_minor', 'native_residual_minor', 'acquisition_mode', 'policy_snapshot', 'archived_at']);
        });
        Schema::dropIfExists('asset_policies');
    }
};

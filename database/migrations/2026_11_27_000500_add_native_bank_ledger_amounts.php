<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->string('native_currency', 3)->nullable();
            $table->bigInteger('native_amount_minor')->nullable();
        });
        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->string('currency', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bank_reconciliations', fn (Blueprint $table) => $table->dropColumn('currency'));
        Schema::table('journal_lines', fn (Blueprint $table) => $table->dropColumn(['native_currency', 'native_amount_minor']));
    }
};

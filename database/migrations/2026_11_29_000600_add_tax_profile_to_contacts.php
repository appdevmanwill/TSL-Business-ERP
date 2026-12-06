<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('registration_number', 100)->nullable();
            $table->string('entity_type', 30)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('contacts')->whereNotNull('registration_number')->orWhereNotNull('entity_type')->exists()) {
            throw new RuntimeException('Preserve the recorded contact tax profiles before rolling back this migration.');
        }
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn(['registration_number', 'entity_type']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signatories', function (Blueprint $table) {
            $table->foreignId('authorized_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::table('business_documents', fn (Blueprint $table) => $table->json('signature_confirmation')->nullable());
        Schema::table('payments', fn (Blueprint $table) => $table->text('notes')->nullable());
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('notes'));
        Schema::table('business_documents', fn (Blueprint $table) => $table->dropColumn('signature_confirmation'));
        Schema::table('signatories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('authorized_user_id');
        });
    }
};

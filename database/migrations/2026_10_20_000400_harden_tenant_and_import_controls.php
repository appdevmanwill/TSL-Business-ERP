<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_user', function (Blueprint $table) {
            $table->string('status')->default('active')->index();
        });
        Schema::create('migration_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('source_sha256', 64);
            $table->foreignId('migration_job_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['company_id', 'source_sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_imports');
        Schema::table('company_user', fn (Blueprint $table) => $table->dropColumn('status'));
    }
};

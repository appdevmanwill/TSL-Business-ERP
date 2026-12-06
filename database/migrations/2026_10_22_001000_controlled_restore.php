<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portability_review_records', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('artifact_id')->constrained('portability_artifacts')->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('ordinal');
            $table->string('entity', 64);
            $table->string('source_ref', 160);
            $table->string('classification', 24);
            $table->string('label');
            $table->json('source_summary');
            $table->json('local_candidates');
            $table->json('allowed_choices');
            $table->string('selected_choice', 180)->default('skip');
            $table->timestamps();
            $table->unique(['artifact_id', 'source_ref']);
            $table->index(['artifact_id', 'ordinal']);
        });
        Schema::create('portability_import_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('artifact_id')->constrained('portability_artifacts')->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('mode', 24);
            $table->string('status', 24);
            $table->string('fingerprint', 64);
            $table->string('package_sha256', 64);
            $table->json('report');
            $table->timestamps();
            $table->unique(['artifact_id', 'fingerprint']);
        });
        Schema::create('portability_import_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('source_company_ref', 64);
            $table->string('source_ref', 160);
            $table->string('source_sha256', 64);
            $table->string('entity', 64);
            $table->unsignedBigInteger('target_id');
            $table->foreignUuid('run_id')->constrained('portability_import_runs')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'source_company_ref', 'source_ref'], 'portable_source_identity');
        });
        foreach (['execute' => 'Execute explicitly reviewed data restore', 'historical' => 'Restore verified historical financial records'] as $action => $name) {
            $slug = 'portability.'.$action;
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'portability', 'created_at' => now(), 'updated_at' => now()]);
            $permission = DB::table('permissions')->where('slug', $slug)->value('id');
            foreach (DB::table('roles')->whereNotNull('company_id')->where('slug', 'owner')->where('system', true)->pluck('id') as $role) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('portability_import_records');
        Schema::dropIfExists('portability_import_runs');
        Schema::dropIfExists('portability_review_records');
    }
};

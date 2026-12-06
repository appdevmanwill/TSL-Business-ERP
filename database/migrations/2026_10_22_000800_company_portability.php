<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portability_artifacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('scope', 16)->nullable();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24);
            $table->string('path')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->json('summary')->nullable();
            $table->json('report')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['company_id', 'user_id', 'created_at']);
            $table->index('expires_at');
        });
        foreach (['export_own', 'export_user', 'export_company', 'inspect', 'view_report'] as $action) {
            $slug = 'portability.'.$action;
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => 'Data portability: '.str_replace('_', ' ', $action),
                'module' => 'portability', 'created_at' => now(), 'updated_at' => now()]);
            $permissionId = DB::table('permissions')->where('slug', $slug)->value('id');
            // Only the established protected company owner role receives new capabilities.
            foreach (DB::table('roles')->whereNotNull('company_id')->where('slug', 'owner')->where('system', true)->pluck('id') as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('portability_artifacts');
        // Keep permission definitions/grants: rollback must not remove pre-existing delegated authority.
    }
};

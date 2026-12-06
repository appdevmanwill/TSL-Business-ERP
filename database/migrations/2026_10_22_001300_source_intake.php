<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_sources', function (Blueprint $t) {
            $t->id();
            $t->uuid('batch_uuid');
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('original_name', 200);
            $t->string('path');
            $t->string('sha256', 64);
            $t->string('mime', 150);
            $t->unsignedBigInteger('size');
            $t->string('method', 100);
            $t->text('text_preview')->nullable();
            $t->json('warnings');
            $t->timestamps();
            $t->index(['company_id', 'sha256']);
        });
        Schema::create('intake_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('source_id')->constrained('intake_sources')->restrictOnDelete();
            $t->unsignedInteger('row_number');
            $t->string('mode', 20);
            $t->string('status', 20)->default('review');
            $t->boolean('included')->default(true);
            $t->json('fields');
            $t->json('warnings');
            $t->json('duplicates');
            $t->unsignedInteger('revision')->default(1);
            $t->string('target_type', 20)->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status', 'id']);
            $t->unique(['source_id', 'row_number']);
        });
        foreach (['intake.view', 'intake.create', 'intake.review'] as $slug) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => ucwords(str_replace('.', ' ', $slug)), 'module' => 'intake', 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('permissions')->where('slug', $slug)->value('id');
            foreach (DB::table('roles')->whereNotNull('company_id')->where('slug', 'owner')->where('system', true)->pluck('id') as $role) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $role]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_items');
        Schema::dropIfExists('intake_sources');
    }
};

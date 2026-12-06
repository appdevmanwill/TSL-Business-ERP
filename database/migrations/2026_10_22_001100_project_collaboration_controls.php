<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('completed_on')->nullable();
            $table->decimal('budget_exchange_rate', 20, 8)->nullable();
            $table->index(['company_id', 'status', 'ends_on']);
        });
        Schema::create('record_annotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('record_type', 24);
            $table->unsignedBigInteger('record_id');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('body');
            $table->boolean('flagged')->default(false);
            $table->string('status', 16)->default('open');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'record_type', 'record_id']);
        });
        foreach (['roles.manage' => 'Manage delegated company roles', 'collaboration.comment' => 'Add internal record comments and review flags', 'collaboration.moderate' => 'Resolve and reopen team review flags', 'tax.manage' => 'Manage company TaxCodes and statutory policies'] as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => explode('.', $slug)[0], 'created_at' => now(), 'updated_at' => now()]);
            $permission = DB::table('permissions')->where('slug', $slug)->value('id');
            foreach (DB::table('roles')->whereNotNull('company_id')->where('slug', 'owner')->where('system', true)->pluck('id') as $role) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('record_annotations');
        Schema::table('projects', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'status', 'ends_on']);
            $table->dropConstrainedForeignId('manager_id');
            $table->dropColumn(['description', 'completed_on', 'budget_exchange_rate']);
        });
    }
};

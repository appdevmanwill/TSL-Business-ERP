<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSION = 'projects.approve_changes';

    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('terms_locked')->default(false);
        });
        DB::table('projects')->where('status', '!=', 'draft')->update(['terms_locked' => true]);

        Schema::create('project_change_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('number', 48);
            $table->string('status', 16);
            $table->string('reference', 160);
            $table->string('active_reference_key', 64)->nullable();
            $table->date('evidence_on');
            $table->date('effective_on')->nullable();
            $table->text('scope_change');
            $table->json('original_terms');
            $table->json('proposed_terms');
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
            $table->unique(['project_id', 'active_reference_key'], 'project_change_orders_active_ref_unique');
            $table->index(['project_id', 'status', 'effective_on'], 'project_change_orders_effective_index');
        });

        DB::table('permissions')->insertOrIgnore(['slug' => self::PERMISSION, 'name' => 'Independently review project change orders',
            'module' => 'projects', 'created_at' => now(), 'updated_at' => now()]);
        $permission = DB::table('permissions')->where('slug', self::PERMISSION)->value('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->orderBy('id')->chunkById(200, function ($roles) use ($permission) {
            foreach ($roles as $role) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permission]);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('project_change_orders')->exists()) {
            throw new RuntimeException('Preserve project change orders and their approval history in a managed backup.');
        }
        Schema::dropIfExists('project_change_orders');
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('terms_locked');
        });
        DB::table('permissions')->where('slug', self::PERMISSION)->delete();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OVERRIDE = 'procurement.override_budget';

    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('budget_mode', 16)->default('off');
            $table->string('budget_policy_reference', 240)->nullable();
        });
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('withdrawal_reason', 500)->nullable();
            $table->bigInteger('budget_exception_minor')->nullable();
            $table->bigInteger('budget_exception_ceiling_minor')->nullable();
            $table->string('budget_exception_mode', 16)->nullable();
            $table->index(['company_id', 'project_id', 'reviewed_at'], 'project_purchase_reservations');
        });
        DB::table('permissions')->insertOrIgnore(['slug' => self::OVERRIDE, 'name' => 'Approve a project purchase budget exception',
            'module' => 'procurement', 'created_at' => now(), 'updated_at' => now()]);
        $permission = DB::table('permissions')->where('slug', self::OVERRIDE)->value('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->orderBy('id')->chunkById(200, function ($roles) use ($permission) {
            DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => ['role_id' => $role->id, 'permission_id' => $permission])->all());
        });
    }

    public function down(): void
    {
        Schema::table('purchase_requests', fn (Blueprint $table) => $table->dropIndex('project_purchase_reservations'));
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('withdrawn_by');
            $table->dropColumn(['withdrawn_at', 'withdrawal_reason', 'budget_exception_minor', 'budget_exception_ceiling_minor', 'budget_exception_mode']);
        });
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn(['budget_mode', 'budget_policy_reference']));
        DB::table('permissions')->where('slug', self::OVERRIDE)->delete();
    }
};

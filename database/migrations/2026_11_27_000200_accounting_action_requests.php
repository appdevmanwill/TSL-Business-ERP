<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_action_requests')) {
            Schema::create('accounting_action_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->string('action', 32);
                $table->unsignedBigInteger('target_id');
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->date('effective_date')->nullable();
                $table->string('reason', 500);
                $table->json('snapshot');
                $table->char('state_sha256', 64);
                $table->string('status', 16)->default('pending');
                $table->boolean('pending')->nullable()->default(true);
                $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->string('resolution_note', 500)->nullable();
                $table->unsignedBigInteger('result_id')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'action', 'target_id', 'pending'], 'accounting_action_pending_unique');
                $table->index(['company_id', 'status', 'id'], 'accounting_action_queue_index');
            });
        }

        DB::table('permissions')->insertOrIgnore([
            'slug' => 'accounting.actions.approve', 'name' => 'Approve protected accounting actions',
            'module' => 'accounting', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $permission = DB::table('permissions')->where('slug', 'accounting.actions.approve')->value('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->orderBy('id')->chunkById(400, function ($roles) use ($permission) {
            DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => [
                'role_id' => $role->id, 'permission_id' => $permission,
            ])->all());
        });
    }

    public function down(): void
    {
        // A source rollback retains unresolved requests and their audit history.
    }
};

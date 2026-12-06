<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'timesheets.view' => 'View own timesheets',
        'timesheets.record' => 'Submit own time for review',
        'timesheets.review' => 'Review submitted staff time',
        'timesheets.allocate' => 'Prepare payroll labour allocations',
        'timesheets.post' => 'Independently post payroll labour allocations',
    ];

    public function up(): void
    {
        Schema::create('timesheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('worked_on');
            $table->date('active_day')->nullable();
            $table->string('status', 16);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'user_id', 'active_day']);
            $table->index(['company_id', 'status', 'worked_on']);
        });
        Schema::create('labour_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_line_id')->constrained('journal_lines')->restrictOnDelete();
            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('claimed_line_id')->nullable()->unique()->constrained('journal_lines')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('reversal_journal_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversal_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('posting_on');
            $table->date('reversal_on')->nullable();
            $table->string('status', 16);
            $table->string('reference', 160);
            $table->string('review_note', 500)->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->bigInteger('source_minor');
            $table->bigInteger('allocated_minor');
            $table->json('worker_plan');
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
        Schema::create('timesheet_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('timesheet_id')->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('labour_allocation_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('reallocate_from')->nullable();
            $table->unsignedSmallInteger('minutes');
            $table->string('activity', 240);
            $table->timestamps();
        });
        Schema::create('labour_project_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('labour_allocation_id')->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_line_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
        });
        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'timesheets', 'created_at' => now(), 'updated_at' => now()]);
        }
        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        DB::table('roles')->where('slug', 'owner')->where('system', true)->orderBy('id')->chunkById(200, function ($roles) use ($ids) {
            foreach ($roles as $role) {
                DB::table('permission_role')->insertOrIgnore(array_map(fn ($id) => ['role_id' => $role->id, 'permission_id' => $id], $ids));
            }
        });
    }

    public function down(): void
    {
        if (DB::table('timesheets')->exists() || DB::table('labour_allocations')->exists()) {
            throw new RuntimeException('Preserve timesheets and linked labour journals in a managed backup.');
        }
        foreach (['labour_project_costs', 'timesheet_lines', 'labour_allocations', 'timesheets'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->delete();
    }
};

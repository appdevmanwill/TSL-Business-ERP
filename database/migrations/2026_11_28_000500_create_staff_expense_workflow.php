<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'staff_expenses.view' => 'View own staff expenses and advances',
        'staff_expenses.submit' => 'Prepare own staff expenses and advances',
        'staff_expenses.review' => 'Independently review staff expenses and advances',
        'staff_expenses.post' => 'Post approved staff expenses and advances',
    ];

    public function up(): void
    {
        Schema::create('staff_expense_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('advance_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 240);
            $table->timestamps();
        });
        Schema::create('staff_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('advance_id')->nullable()->constrained('staff_expenses')->restrictOnDelete();
            $table->foreignId('correction_of_id')->nullable()->constrained('staff_expenses')->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('advance_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('cash_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('number', 80);
            $table->string('kind', 16);
            $table->string('status', 16)->default('draft');
            $table->string('currency', 3);
            $table->date('occurred_on');
            $table->date('posted_on')->nullable();
            $table->bigInteger('amount_minor');
            $table->bigInteger('applied_minor')->default(0);
            $table->bigInteger('cash_change_minor')->default(0);
            $table->string('purpose', 500);
            $table->string('review_note', 500)->nullable();
            $table->string('cash_reference', 240)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'advance_id', 'status']);
            $table->index(['company_id', 'correction_of_id', 'status'], 'staff_expense_correction_status');
            $table->index(['company_id', 'created_by', 'status']);
        });
        Schema::create('staff_expense_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_expense_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('description', 240);
            $table->bigInteger('amount_minor');
            $table->timestamps();
        });

        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'staff_expenses',
                'created_at' => now(), 'updated_at' => now()]);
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
        Schema::dropIfExists('staff_expense_lines');
        Schema::dropIfExists('staff_expenses');
        Schema::dropIfExists('staff_expense_policies');
        DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->delete();
    }
};

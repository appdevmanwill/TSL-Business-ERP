<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'payroll.view' => 'View private payroll and employee compensation',
        'payroll.manage' => 'Maintain employee records and compensation terms',
        'payroll.prepare' => 'Prepare monthly payroll from reviewed evidence',
        'payroll.post' => 'Independently review and post payroll',
    ];

    private const ACCOUNTS = ['wages', 'employer', 'salaries', 'paye', 'pension', 'nhf', 'nsitf', 'itf'];

    public function up(): void
    {
        Schema::create('payroll_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->restrictOnDelete();
            foreach (self::ACCOUNTS as $account) {
                $table->foreignId($account.'_account_id')->constrained('accounts')->restrictOnDelete();
            }
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 160);
            $table->timestamps();
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('housing_minor')->default(0);
            $table->bigInteger('transport_minor')->default(0);
            $table->bigInteger('allowance_minor')->default(0);
            $table->unique(['company_id', 'user_id'], 'payroll_employee_user_unique');
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->foreignId('payroll_control_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('reversal_journal_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversal_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('claimed_month')->nullable();
            $table->date('posting_on')->nullable();
            $table->date('reversal_on')->nullable();
            $table->string('reference', 160)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->json('summary')->nullable();
            $table->json('reversal_history')->nullable();
            $table->unique(['company_id', 'claimed_month']);
        });
        Schema::table('payroll_lines', function (Blueprint $table) {
            $table->foreignId('employee_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'payroll', 'created_at' => now(), 'updated_at' => now()]);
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
        if (DB::table('payroll_controls')->exists() || DB::table('payroll_runs')->whereNotNull('payroll_control_id')->exists()
            || DB::table('employees')->whereNotNull('user_id')->orWhere('housing_minor', '>', 0)
                ->orWhere('transport_minor', '>', 0)->orWhere('allowance_minor', '>', 0)->exists()) {
            throw new RuntimeException('Preserve the payroll controls, employee compensation and reviewed payroll history in a managed backup.');
        }
        Schema::table('payroll_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('employee_user_id'));
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'claimed_month']);
            $table->dropUnique(['journal_entry_id']);
            $table->dropUnique(['reversal_journal_id']);
            foreach (['payroll_control_id', 'journal_entry_id', 'reversal_journal_id', 'prepared_by', 'reviewed_by', 'reversal_requested_by', 'reversed_by'] as $field) {
                $table->dropConstrainedForeignId($field);
            }
            $table->dropColumn(['claimed_month', 'posting_on', 'reversal_on', 'reference', 'review_note', 'reversal_reason', 'reviewed_at', 'summary', 'reversal_history']);
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('payroll_employee_user_unique');
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['housing_minor', 'transport_minor', 'allowance_minor']);
        });
        Schema::dropIfExists('payroll_controls');
        DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->delete();
    }
};

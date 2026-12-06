<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->text('payroll_beneficiary')->nullable());
        Schema::create('payroll_bank_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('active_bank_id')->nullable()->unique()->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 150);
            $table->boolean('with_header')->default(true);
            $table->json('columns');
            $table->timestamps();
        });
        Schema::create('payroll_bank_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_run_id')->constrained()->restrictOnDelete();
            $table->foreignId('claimed_run_id')->nullable()->unique()->constrained('payroll_runs')->restrictOnDelete();
            $table->foreignId('payroll_bank_layout_id')->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('void_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->longText('snapshot');
            $table->string('reference', 160);
            $table->string('status', 15);
            $table->string('sha256', 64)->nullable();
            $table->bigInteger('amount_minor');
            $table->string('review_note', 500)->nullable();
            $table->string('void_evidence', 500)->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
        Schema::table('payroll_settlements', function (Blueprint $table) {
            $table->foreignId('bank_file_id')->nullable()->constrained('payroll_bank_files')->restrictOnDelete();
            $table->foreignId('claimed_bank_file_id')->nullable()->unique('payroll_settlement_bank_file_claim')
                ->constrained('payroll_bank_files')->restrictOnDelete();
        });
        DB::table('permissions')->insertOrIgnore(['slug' => 'payroll.bank', 'name' => 'Access restricted payroll bank file workflows',
            'module' => 'payroll', 'created_at' => now(), 'updated_at' => now()]);
        $permission = DB::table('permissions')->where('slug', 'payroll.bank')->value('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->chunkById(200, function ($roles) use ($permission) {
            DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => ['role_id' => $role->id, 'permission_id' => $permission])->all());
        });
    }

    public function down(): void
    {
        if (DB::table('payroll_bank_files')->exists() || DB::table('payroll_bank_layouts')->exists() || DB::table('employees')->whereNotNull('payroll_beneficiary')->exists()) {
            throw new RuntimeException('Keep the payroll bank file, beneficiary and approval history in a managed backup.');
        }
        Schema::table('payroll_settlements', function (Blueprint $table) {
            $table->dropForeign(['claimed_bank_file_id']);
            $table->dropForeign(['bank_file_id']);
        });
        Schema::table('payroll_settlements', function (Blueprint $table) {
            $table->dropUnique('payroll_settlement_bank_file_claim');
            $table->dropColumn(['claimed_bank_file_id', 'bank_file_id']);
        });
        Schema::dropIfExists('payroll_bank_files');
        Schema::dropIfExists('payroll_bank_layouts');
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('payroll_beneficiary'));
        DB::table('permissions')->where('slug', 'payroll.bank')->delete();
    }
};

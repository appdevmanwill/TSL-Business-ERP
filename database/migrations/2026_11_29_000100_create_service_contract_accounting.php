<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'contracts.view' => 'View service contracts and recognition history',
        'contracts.prepare' => 'Prepare service contracts and performance evidence',
        'contracts.review' => 'Independently review service contracts and revenue recognition',
    ];

    public function up(): void
    {
        Schema::create('contract_accounting_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('asset_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('liability_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 160);
            $table->timestamps();
        });
        Schema::create('service_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('policy_id')->constrained('contract_accounting_policies')->restrictOnDelete();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('claimed_project_id')->nullable()->unique()->constrained('projects')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('income_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_code_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 160);
            $table->string('allocation_basis', 500);
            $table->string('status', 16);
            $table->date('agreed_on');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('last_posted_on')->nullable();
            $table->bigInteger('price_minor');
            $table->bigInteger('billed_minor')->default(0);
            $table->bigInteger('earned_minor')->default(0);
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
        Schema::create('contract_obligations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_contract_id')->constrained()->restrictOnDelete();
            $table->string('description', 240);
            $table->string('method', 16);
            $table->string('basis', 500);
            $table->bigInteger('price_minor');
            $table->unsignedSmallInteger('earned_bps')->default(0);
            $table->bigInteger('earned_minor')->default(0);
            $table->timestamps();
        });
        Schema::create('contract_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_contract_id')->constrained()->restrictOnDelete();
            $table->foreignId('contract_obligation_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('business_document_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->string('evidence', 240)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->date('posting_on');
            $table->unsignedSmallInteger('target_bps')->nullable();
            $table->bigInteger('amount_minor');
            $table->bigInteger('asset_delta_minor');
            $table->bigInteger('liability_delta_minor');
            $table->string('review_digest', 64)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['service_contract_id', 'status', 'posting_on'], 'contract_movements_effective_index');
        });
        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'contracts', 'created_at' => now(), 'updated_at' => now()]);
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
        if (DB::table('contract_accounting_policies')->exists() || DB::table('service_contracts')->exists()) {
            throw new RuntimeException('Preserve configured accounts and recorded contract history in a managed backup.');
        }
        foreach (['contract_movements', 'contract_obligations', 'service_contracts', 'contract_accounting_policies'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->delete();
    }
};

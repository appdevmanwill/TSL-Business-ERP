<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'billing.view' => 'View recurring invoices and schedule history',
        'billing.prepare' => 'Propose recurring invoices and generate reviewed drafts',
        'billing.review' => 'Independently review and manage recurring invoice schedules',
    ];

    public function up(): void
    {
        Schema::create('invoice_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_document_id')->constrained('business_documents')->restrictOnDelete();
            $table->foreignId('claimed_source_id')->nullable()->unique()->constrained('business_documents')->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 100);
            $table->string('reference_key', 100);
            $table->string('claimed_reference', 100)->nullable();
            $table->string('source_digest', 64);
            $table->string('status', 14);
            $table->unsignedTinyInteger('interval_months');
            $table->unsignedSmallInteger('due_days');
            $table->boolean('month_end')->default(false);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('next_on')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 400)->nullable();
            $table->string('last_error', 240)->nullable();
            $table->timestamp('retry_after')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'claimed_reference']);
            $table->index(['company_id', 'reference_key']);
            $table->index(['status', 'next_on']);
        });
        Schema::create('invoice_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_schedule_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_document_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('scheduled_on');
            $table->string('kind', 16);
            $table->string('note', 400)->nullable();
            $table->timestamps();
            $table->unique(['invoice_schedule_id', 'scheduled_on']);
        });

        foreach (self::PERMISSIONS as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'billing', 'created_at' => now(), 'updated_at' => now()]);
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
        if (DB::table('invoice_schedules')->exists()) {
            throw new RuntimeException('Preserve the reviewed recurring invoice schedules and history in a managed backup.');
        }
        Schema::dropIfExists('invoice_occurrences');
        Schema::dropIfExists('invoice_schedules');
        DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->delete();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_reviews')) {
            Schema::create('payment_reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('source_invoice_id')->nullable()->constrained('business_documents')->restrictOnDelete();
                $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
                $table->string('status', 16)->default('pending');
                $table->json('intent');
                $table->json('snapshot');
                $table->char('review_sha256', 64);
                $table->timestamp('resolved_at')->nullable();
                $table->string('resolution_note', 500)->nullable();
                $table->timestamps();
                $table->index(['company_id', 'status', 'id']);
            });
        }

        DB::table('permissions')->insertOrIgnore([
            'slug' => 'payments.prepare', 'name' => 'Prepare payments and receipts', 'module' => 'payments',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $prepare = DB::table('permissions')->where('slug', 'payments.prepare')->value('id');
        $post = DB::table('permissions')->where('slug', 'payments.post')->value('id');
        if ($post) {
            DB::table('permission_role')->where('permission_id', $post)->orderBy('role_id')->chunk(400, function ($roles) use ($prepare) {
                DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => [
                    'role_id' => $role->role_id, 'permission_id' => $prepare,
                ])->all());
            });
        }
    }

    public function down(): void
    {
        // Preserve pending review requests, permission assignments, and posted history on source rollback.
    }
};

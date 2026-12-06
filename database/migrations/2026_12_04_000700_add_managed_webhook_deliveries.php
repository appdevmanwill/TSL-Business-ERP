<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhooks', function (Blueprint $table) {
            $table->timestamp('configured_at')->nullable();
            $table->index(['company_id', 'active'], 'webhooks_company_active_idx');
        });
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->uuid('delivery_uuid')->nullable()->unique('webhook_delivery_uuid_uq');
            $table->string('source_key', 100)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('failure_reason', 40)->nullable();
            $table->unique(['webhook_id', 'source_key'], 'webhook_delivery_source_uq');
            $table->index(['status', 'next_attempt_at', 'id'], 'webhook_delivery_due_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('webhooks')->whereNotNull('configured_at')->exists() || DB::table('webhook_deliveries')->whereNotNull('delivery_uuid')->exists()) {
            throw new RuntimeException('Preserve managed webhook subscriptions and delivery history when rolling back.');
        }
        // InnoDB can replace an implicit foreign-key index with a new composite index.
        if (DB::getDriverName() === 'mysql') {
            foreach (['webhooks' => 'company_id', 'webhook_deliveries' => 'webhook_id'] as $name => $column) {
                if (! Schema::hasIndex($name, [$column])) {
                    Schema::table($name, fn (Blueprint $table) => $table->index($column, $name.'_'.$column.'_foreign'));
                }
            }
        }
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropUnique('webhook_delivery_uuid_uq');
            $table->dropUnique('webhook_delivery_source_uq');
            $table->dropIndex('webhook_delivery_due_idx');
            $table->dropColumn(['delivery_uuid', 'source_key', 'next_attempt_at', 'failure_reason']);
        });
        Schema::table('webhooks', function (Blueprint $table) {
            $table->dropIndex('webhooks_company_active_idx');
            $table->dropColumn('configured_at');
        });
    }
};

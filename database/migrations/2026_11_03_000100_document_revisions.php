<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_documents', function (Blueprint $table) {
            $table->unsignedInteger('revision_number')->default(1);
            $table->boolean('revision_requires_signer')->default(false);
        });
        Schema::table('document_recovery_drafts', function (Blueprint $table) {
            $table->unsignedInteger('document_revision')->default(1);
        });
        Schema::create('document_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_document_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->string('prior_status', 30);
            $table->string('reason', 1000);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->uuid('request_key');
            $table->char('request_sha256', 64);
            $table->char('content_sha256', 64);
            $table->json('snapshot');
            // Private immutable archive, committed atomically with the reopened document.
            $table->longText('pdf_base64');
            $table->char('pdf_sha256', 64);
            $table->timestamp('created_at');
            $table->unique(['business_document_id', 'revision_number'], 'document_revision_unique');
            $table->unique(['company_id', 'request_key'], 'document_revision_request_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Document revision history must be retained. Use a compatible guarded build or maintenance mode; destructive rollback is unsupported.');
    }
};

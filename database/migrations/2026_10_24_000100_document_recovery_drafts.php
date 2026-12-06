<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_recovery_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('business_documents')->cascadeOnDelete();
            $table->string('type', 30);
            $table->json('payload');
            $table->unsignedInteger('revision')->default(1);
            // Tombstones prevent delayed autosaves resurrecting a completed form.
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'user_id', 'type', 'consumed_at'], 'recovery_owner_type');
            $table->index(['company_id', 'user_id', 'document_id'], 'recovery_owner_document');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_recovery_drafts');
    }
};

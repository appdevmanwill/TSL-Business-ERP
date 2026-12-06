<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_documents', function (Blueprint $table) {
            // Existing records remain valid; issued snapshots are populated by
            // the document lifecycle, never by an inferred historical backfill.
            $table->json('customer_snapshot')->nullable();
            $table->json('presentation')->nullable();
            $table->json('presentation_snapshot')->nullable();
            $table->foreignId('converted_from_document_id')->nullable()->constrained('business_documents')->restrictOnDelete();
            $table->unique(['company_id', 'converted_from_document_id'], 'documents_company_conversion_unique');
        });

        Schema::create('document_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedInteger('version')->default(1);
            $table->json('schema');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name', 'version']);
        });

        Schema::create('currency_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('base_currency', 3);
            $table->string('currency', 3);
            $table->decimal('rate', 20, 8);
            $table->date('effective_date');
            $table->string('description', 255)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'currency', 'effective_date'], 'company_currency_effective_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_rates');
        Schema::dropIfExists('document_templates');
        Schema::table('business_documents', function (Blueprint $table) {
            $table->dropUnique('documents_company_conversion_unique');
            $table->dropForeign(['converted_from_document_id']);
            $table->dropColumn(['customer_snapshot', 'presentation', 'presentation_snapshot', 'converted_from_document_id']);
        });
    }
};

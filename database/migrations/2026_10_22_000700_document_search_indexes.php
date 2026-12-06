<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_documents', function (Blueprint $table) {
            $table->index(['company_id', 'type', 'issue_date', 'id'], 'documents_company_type_issue_index');
            $table->index(['company_id', 'status', 'due_date'], 'documents_company_status_due_index');
            $table->index(['company_id', 'source_document_id', 'type', 'status'], 'documents_company_credit_source_index');
        });
    }

    public function down(): void
    {
        Schema::table('business_documents', function (Blueprint $table) {
            $table->dropIndex('documents_company_type_issue_index');
            $table->dropIndex('documents_company_status_due_index');
            $table->dropIndex('documents_company_credit_source_index');
        });
    }
};

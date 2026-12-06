<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oem_licenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 160);
            $table->string('entitlement_reference', 160);
            $table->string('reference_key', 64);
            $table->timestamps();
            $table->unique(['company_id', 'supplier_id', 'reference_key'], 'oem_licenses_company_supplier_ref_unique');
        });

        Schema::create('oem_license_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('oem_license_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('renew_by_on');
            $table->unsignedInteger('seats');
            $table->string('evidence_reference', 160);
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['oem_license_id', 'status', 'starts_on'], 'oem_terms_license_status_start_index');
        });
    }

    public function down(): void
    {
        if (DB::table('oem_licenses')->exists()) {
            throw new RuntimeException('Preserve the OEM licence and renewal history in a managed backup.');
        }
        Schema::dropIfExists('oem_license_terms');
        Schema::dropIfExists('oem_licenses');
    }
};

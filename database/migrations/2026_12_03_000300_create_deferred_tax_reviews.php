<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deferred_tax_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('prior_review_id')->nullable()->constrained('deferred_tax_reviews')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            foreach (['asset', 'liability', 'expense', 'oci', 'equity'] as $kind) {
                $table->foreignId($kind.'_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            }
            $table->date('reported_on');
            $table->string('currency', 3);
            $table->string('status', 12);
            $table->string('reference', 500);
            $table->string('review_reference', 500)->nullable();
            $table->json('review_basis');
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status', 'reported_on'], 'deferred_tax_reviews_period');
        });
        Schema::create('deferred_tax_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deferred_tax_review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('source_offset_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('description', 160);
            $table->string('authority', 100);
            $table->string('kind', 12);
            $table->string('attribution', 12);
            $table->bigInteger('book_minor');
            $table->bigInteger('tax_basis_minor');
            $table->decimal('rate_percent', 9, 6);
            $table->bigInteger('difference_minor');
            $table->unsignedBigInteger('recognized_basis_minor');
            $table->unsignedBigInteger('asset_minor');
            $table->unsignedBigInteger('liability_minor');
            $table->unsignedBigInteger('unrecognized_minor');
            $table->string('basis_reference', 500);
            $table->string('recognition_reference', 500)->nullable();
            $table->boolean('exception')->default(false);
            $table->timestamps();
            $table->unique(['deferred_tax_review_id', 'code'], 'deferred_tax_items_code');
        });
    }

    public function down(): void
    {
        if (DB::table('deferred_tax_reviews')->exists()) {
            throw new RuntimeException('Preserve deferred tax schedules and journal links before rolling back.');
        }
        Schema::dropIfExists('deferred_tax_items');
        Schema::dropIfExists('deferred_tax_reviews');
    }
};

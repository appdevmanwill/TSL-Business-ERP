<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('software_intangibles', function (Blueprint $table) {
            $table->unsignedBigInteger('impairment_minor')->default(0);
            $table->date('disposed_on')->nullable();
        });
        Schema::create('software_asset_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('software_intangible_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('kind', 20);
            $table->string('status', 16);
            $table->date('effective_on');
            $table->string('evidence_reference', 160);
            $table->text('assessment');
            $table->unsignedSmallInteger('remaining_life_months')->nullable();
            $table->unsignedBigInteger('recoverable_minor')->nullable();
            $table->unsignedBigInteger('proceeds_minor')->nullable();
            foreach (['impairment_account_id', 'impairment_expense_id', 'cash_account_id', 'gain_account_id', 'loss_account_id'] as $column) {
                $table->foreignId($column)->nullable()->constrained('accounts')->restrictOnDelete();
            }
            $table->date('schedule_ends_on');
            $table->unsignedBigInteger('amortised_before_minor');
            $table->unsignedBigInteger('impairment_before_minor');
            $table->unsignedBigInteger('impairment_after_minor');
            $table->unsignedBigInteger('carrying_before_minor');
            $table->unsignedBigInteger('carrying_after_minor');
            $table->unsignedBigInteger('unimpaired_before_minor');
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reference', 500)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['software_intangible_id', 'status', 'id']);
            $table->unique(['software_intangible_id', 'sequence'], 'software_action_sequence_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('software_asset_actions')->exists()) {
            throw new RuntimeException('Preserve recorded software asset actions before rolling back.');
        }
        Schema::dropIfExists('software_asset_actions');
        Schema::table('software_intangibles', fn (Blueprint $table) => $table->dropColumn(['impairment_minor', 'disposed_on']));
    }
};

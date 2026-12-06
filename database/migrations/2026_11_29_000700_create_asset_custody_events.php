<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_custody_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fixed_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 12);
            $table->date('occurred_on');
            $table->string('previous_custodian')->nullable();
            $table->string('previous_employee_number')->nullable();
            $table->string('previous_location')->nullable();
            $table->string('custodian')->nullable();
            $table->string('employee_number')->nullable();
            $table->string('location', 150);
            $table->string('reference', 255);
            $table->timestamps();
            $table->index(['fixed_asset_id', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('asset_custody_events')->exists()) {
            throw new RuntimeException('Preserve recorded equipment custody before rolling back this migration.');
        }
        Schema::dropIfExists('asset_custody_events');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posting_request_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('operation', 150);
            $table->uuid('request_key');
            $table->string('payload_sha256', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('response_location')->nullable();
            $table->text('success_message')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'user_id', 'operation', 'request_key'], 'posting_receipt_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_request_receipts');
    }
};

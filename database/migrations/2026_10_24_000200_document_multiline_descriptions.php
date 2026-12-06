<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Widening preserves existing descriptions and permits genuine multiline item text.
        Schema::table('business_document_lines', fn (Blueprint $table) => $table->text('description')->change());
    }

    public function down(): void
    {
        // Retain widened storage: shrinking would truncate documents created after this update.
    }
};

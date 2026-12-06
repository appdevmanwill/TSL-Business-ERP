<?php

use App\Services\IntakeFingerprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_items', function (Blueprint $t) {
            $t->string('identity_sha256', 64)->nullable();
            $t->string('amount_sha256', 64)->nullable();
            $t->index(['company_id', 'identity_sha256']);
            $t->index(['company_id', 'amount_sha256']);
        });
        DB::table('intake_items')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $fields = json_decode($row->fields, true, 32, JSON_THROW_ON_ERROR);
                DB::table('intake_items')->where('id', $row->id)->update(IntakeFingerprint::keys($fields));
            }
        });
        Schema::table('business_documents', fn (Blueprint $t) => $t->index(['company_id', 'type', 'issue_date', 'currency', 'total_minor'], 'documents_duplicate_signal'));
        Schema::table('quick_transactions', fn (Blueprint $t) => $t->index(['company_id', 'transaction_date', 'currency', 'total_minor'], 'transactions_duplicate_signal'));
    }

    public function down(): void
    {
        Schema::table('quick_transactions', fn (Blueprint $t) => $t->dropIndex('transactions_duplicate_signal'));
        Schema::table('business_documents', fn (Blueprint $t) => $t->dropIndex('documents_duplicate_signal'));
        Schema::table('intake_items', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'identity_sha256']);
            $t->dropIndex(['company_id', 'amount_sha256']);
            $t->dropColumn(['identity_sha256', 'amount_sha256']);
        });
    }
};

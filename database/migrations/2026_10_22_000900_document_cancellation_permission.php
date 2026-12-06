<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['slug' => 'documents.cancel', 'name' => 'Cancel unposted documents', 'module' => 'documents', 'created_at' => now(), 'updated_at' => now()]);
        $permission = DB::table('permissions')->where('slug', 'documents.cancel')->value('id');
        foreach (DB::table('roles')->whereNotNull('company_id')->where('slug', 'owner')->where('system', true)->pluck('id') as $role) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
        }
    }

    public function down(): void
    {
        // Preserve delegated capability records on source rollback; no business data is removed.
    }
};

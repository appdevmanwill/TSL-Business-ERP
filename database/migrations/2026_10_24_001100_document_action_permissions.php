<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve existing authorised posting roles while making future grants independent.
        $posting = DB::table('permissions')->where('slug', 'documents.post')->value('id');
        $roles = $posting ? DB::table('permission_role')->where('permission_id', $posting)->pluck('role_id') : collect();
        foreach (['documents.approve' => 'Approve documents', 'documents.sign' => 'Sign documents'] as $slug => $name) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'module' => 'documents', 'created_at' => now(), 'updated_at' => now()]);
            $permission = DB::table('permissions')->where('slug', $slug)->value('id');
            foreach ($roles as $role) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
            }
        }
    }

    public function down(): void
    {
        // Permission/audit records remain when rolling source back. No business data is removed.
    }
};

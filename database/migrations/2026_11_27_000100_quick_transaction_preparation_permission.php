<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'slug' => 'transactions.prepare', 'name' => 'Prepare quick transactions', 'module' => 'transactions',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $prepare = DB::table('permissions')->where('slug', 'transactions.prepare')->value('id');
        $post = DB::table('permissions')->where('slug', 'transactions.post')->value('id');
        if ($post) {
            DB::table('permission_role')->where('permission_id', $post)->orderBy('role_id')->chunk(400, function ($roles) use ($prepare) {
                DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => [
                    'role_id' => $role->role_id, 'permission_id' => $prepare,
                ])->all());
            });
        }
    }

    public function down(): void
    {
        // Keep any role assignments made after the upgrade when rolling source back.
    }
};

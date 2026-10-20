<?php
namespace Database\Seeders;

use App\Models\Permission;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (PermissionCatalog::SLUGS as $slug) {
            Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucwords(str_replace(['.', '_'], ' ', $slug)), 'module' => explode('.', $slug)[0]]
            );
        }
        // Do NOT seed shared production credentials or demo users.
    }
}

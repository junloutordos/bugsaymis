<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Permission to create/edit/retire Non-Teaching function catalogue entries (HR; Administrator bypasses).
 * Division Chiefs/Unit Heads reach the page and apply entries by what they head, not by permission.
 *
 * NOTE: production never auto-seeds — run via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\PmFunctionCatalogPermissionSeeder --force
 */
class PmFunctionCatalogPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'pm.function_catalog.manage' => 'Create, edit and retire Non-Teaching function catalogue entries',
    ];

    private const MANAGE_ROLES = ['HR'];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], [
                'module' => 'Employee Functions',
                'description' => $description,
            ]);
        }

        $ids = Permission::whereIn('name', array_keys(self::PERMISSIONS))->pluck('id')->all();
        foreach (self::MANAGE_ROLES as $roleName) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->permissions()->syncWithoutDetaching($ids);
            }
        }
    }
}

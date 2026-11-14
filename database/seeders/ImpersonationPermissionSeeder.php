<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * "View as another user" permission. Administrators already bypass permission
 * checks, but the row is granted explicitly so the route middleware and the
 * Roles screen stay honest.
 *
 * NOTE: production never auto-seeds — run via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\ImpersonationPermissionSeeder --force
 */
class ImpersonationPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'impersonation.start'],
            ['module' => 'Administration', 'description' => 'View the system as another employee or student (audited)']
        );

        Role::where('name', 'Administrator')->first()?->permissions()->syncWithoutDetaching([$permission->id]);
    }
}

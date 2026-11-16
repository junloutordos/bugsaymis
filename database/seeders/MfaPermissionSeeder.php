<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * MFA administration permissions. Administrators bypass checks but the rows are
 * granted explicitly so the Roles screen stays honest.
 *
 * NOTE: production never auto-seeds — run via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\MfaPermissionSeeder --force
 */
class MfaPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $ids = [];
        foreach ([
            'mfa.policy.manage' => 'Set the MFA enforcement date, grant exemptions and send MFA reminders',
            'users.mfa.reset' => "Reset an employee's MFA (audited)",
        ] as $name => $description) {
            $ids[] = Permission::firstOrCreate(
                ['name' => $name],
                ['module' => 'Administration', 'description' => $description]
            )->id;
        }

        Role::where('name', 'Administrator')->first()?->permissions()->syncWithoutDetaching($ids);
    }
}

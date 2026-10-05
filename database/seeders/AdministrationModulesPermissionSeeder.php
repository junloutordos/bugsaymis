<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Announcements + Certificate of Appearance permissions.
 *
 * NOTE: production never auto-seeds — run this via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\AdministrationModulesPermissionSeeder --force
 */
class AdministrationModulesPermissionSeeder extends Seeder
{
    /** name => description */
    private const PERMISSIONS = [
        'announcements.manage' => 'Create, publish, and manage announcements',
        'coa.manage'           => 'Issue and manage Certificates of Appearance for external visitors',
        'coa.request'          => 'Request a Certificate of Appearance for own visitors/guests',
        'coa.approve'          => 'Approve and sign employee Certificate of Appearance requests as OCD',
    ];

    private const MANAGE_ROLES = ['Administrator', 'OCD', 'Records'];
    private const REQUEST_ROLES = ['Administrator', 'Faculty', 'Staff', 'DivisionChief', 'OCD', 'HR', 'MIS', 'Payroll Officer', 'Records'];
    private const APPROVE_ROLES = ['Administrator', 'OCD'];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], [
                'module'      => 'Administration',
                'description' => $description,
            ]);
        }

        $this->grant(self::MANAGE_ROLES, ['announcements.manage', 'coa.manage']);
        $this->grant(self::REQUEST_ROLES, ['coa.request']);
        $this->grant(self::APPROVE_ROLES, ['coa.approve']);
    }

    private function grant(array $roleNames, array $permNames): void
    {
        $ids = Permission::whereIn('name', $permNames)->pluck('id')->all();
        if (empty($ids)) {
            return;
        }
        foreach ($roleNames as $roleName) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->permissions()->syncWithoutDetaching($ids);
            }
        }
    }
}

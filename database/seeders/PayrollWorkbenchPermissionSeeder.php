<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Payroll Workbench permissions.
 *
 * NOTE: production never auto-seeds — run this via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\PayrollWorkbenchPermissionSeeder --force
 */
class PayrollWorkbenchPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'payroll.workbench.view'       => 'View the Payroll Workbench (periods, computed payroll)',
        'payroll.workbench.edit'       => 'Compute payroll and edit workbench amounts',
        'payroll.salary_basis.manage'  => 'Set employee monthly salary basis for payroll',
    ];

    private const ROLES = ['HR', 'Payroll Officer'];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Payroll', 'description' => $description]);
        }

        $ids = Permission::whereIn('name', array_keys(self::PERMISSIONS))->pluck('id')->all();
        foreach (self::ROLES as $roleName) {
            Role::where('name', $roleName)->first()?->permissions()->syncWithoutDetaching($ids);
        }
    }
}

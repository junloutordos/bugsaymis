<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Payroll loans permission.
 *
 * NOTE: production never auto-seeds — run this via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\PayrollLoansPermissionSeeder --force
 */
class PayrollLoansPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'payroll.loans.manage' => 'Record and manage employee loans and recurring payroll deductions',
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

<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Payroll certification, reports and signatory permissions.
 *
 * NOTE: production never auto-seeds — run this via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\PayrollCertificationPermissionSeeder --force
 */
class PayrollCertificationPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'payroll.certify'            => 'See and use the payroll certification panel (signing authority comes from the signatory slot)',
        'payroll.reports.view'       => 'Print the payroll form and download payroll reports and remittance schedules',
        'payroll.signatories.manage' => 'Configure the payroll signatory slots',
    ];

    private const GRANTS = [
        'HR'              => ['payroll.certify', 'payroll.reports.view', 'payroll.signatories.manage'],
        'Payroll Officer' => ['payroll.certify', 'payroll.reports.view'],
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Payroll', 'description' => $description]);
        }
        foreach (self::GRANTS as $roleName => $perms) {
            $ids = Permission::whereIn('name', $perms)->pluck('id')->all();
            Role::where('name', $roleName)->first()?->permissions()->syncWithoutDetaching($ids);
        }
    }
}

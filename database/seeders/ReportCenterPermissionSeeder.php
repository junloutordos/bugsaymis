<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class ReportCenterPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'reports.view'          => 'View the Report Center catalog',
        'reports.export'        => 'Export reports (PDF, Excel, CSV)',
        'reports.hr'            => 'HR & Workforce reports',
        'reports.attendance'    => 'Attendance & DTR reports',
        'reports.leave'         => 'Leave reports',
        'reports.payroll'       => 'Payroll & Finance reports',
        'reports.all-divisions' => 'See report data for all divisions',
    ];

    private const ROLE_GRANTS = [
        'HR'              => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave', 'reports.all-divisions'],
        'DivisionChief'   => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave'],
        'CID Chief'       => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave'],
        'Payroll Officer' => ['reports.view', 'reports.export', 'reports.payroll', 'reports.all-divisions'],
        'Cashier'         => ['reports.view', 'reports.export', 'reports.payroll', 'reports.all-divisions'],
        'OCD'             => ['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave', 'reports.payroll', 'reports.all-divisions'],
    ];

    public function run(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $name => $description) {
            $ids[$name] = Permission::firstOrCreate(
                ['name' => $name],
                ['module' => 'Reports', 'description' => $description],
            )->id;
        }

        foreach (self::ROLE_GRANTS as $roleName => $grants) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->permissions()->syncWithoutDetaching(array_map(fn ($g) => $ids[$g], $grants));
            }
        }
    }
}

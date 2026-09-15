<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * hr.attendance.monitor — the Attendance Monitoring daily status roster
 * (HR / Administrator / OCD / Division Chief). Prod never auto-seeds: run
 * manually via ECS exec after deploy.
 */
class AttendanceMonitoringPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::updateOrCreate(
            ['name' => 'hr.attendance.monitor'],
            [
                'module'      => 'HR',
                'description' => 'View the daily attendance status roster (present/late/absent/on leave)',
            ]
        );

        foreach (['Administrator', 'HR', 'OCD', 'DivisionChief'] as $roleName) {
            Role::where('name', $roleName)->first()
                ?->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }
}

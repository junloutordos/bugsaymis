<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Calendar of Activities (SWR-2026-0003) permissions + the Planning Officer role.
 *
 * NOTE: production never auto-seeds — run this via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\PlanningPermissionSeeder --force
 */
class PlanningPermissionSeeder extends Seeder
{
    /** name => description */
    private const PERMISSIONS = [
        'planning.calendar.manage'   => 'Encode, import, edit and cancel entries in the Calendar of Activities',
        'planning.calendar.budget'   => 'See programmed budgets and the budget report of the Calendar of Activities',
        'planning.calendar.override' => 'Override or reassign a pending date-change request',
    ];

    /** role => permissions */
    private const ROLES = [
        'Planning Officer' => ['planning.calendar.manage', 'planning.calendar.budget', 'planning.calendar.override'],
        'Budget Officer'   => ['planning.calendar.budget'],
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Planning', 'description' => $description]);
        }

        foreach (self::ROLES as $roleName => $permNames) {
            $role = Role::firstOrCreate(['name' => $roleName]);
            $role->permissions()->syncWithoutDetaching(
                Permission::whereIn('name', $permNames)->pluck('id')->all()
            );
        }
    }
}

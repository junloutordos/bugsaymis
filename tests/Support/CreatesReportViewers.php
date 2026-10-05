<?php

namespace Tests\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

trait CreatesReportViewers
{
    /**
     * Viewers get a non-employee account_type so they never appear in the
     * employee lists/counts the reports under test produce.
     */
    protected function viewerWith(array $permissions, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['account_type' => 'report_viewer'], $attrs));
        $role = Role::create(['name' => 'Report Test '.uniqid()]);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                ['module' => 'Reports', 'description' => $name],
            );
            $role->permissions()->attach($permission);
        }
        $user->roles()->attach($role);

        return $user;
    }

    protected function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'status'       => 'active',
            'account_type' => 'employee',
        ], $attrs));
    }
}

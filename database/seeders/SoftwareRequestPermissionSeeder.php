<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class SoftwareRequestPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'software-requests.manage'],
            ['module' => 'MIS'],
        );

        // Administrator only — approving development work is deliberately not delegated to MIS.
        $admin = Role::where('name', 'Administrator')->first();
        if ($admin) {
            $admin->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class StatusPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $names = ['status.view', 'status.manage'];
        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'MIS']);
        }

        $mis = Role::where('name', 'MIS')->first();
        if ($mis) {
            $mis->permissions()->syncWithoutDetaching(Permission::whereIn('name', $names)->pluck('id')->all());
        }
    }
}

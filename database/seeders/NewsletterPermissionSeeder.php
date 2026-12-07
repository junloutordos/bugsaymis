<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class NewsletterPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $names = ['newsletter.manage', 'newsletter.view'];
        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Newsletter']);
        }

        $admin = Role::where('name', 'Administrator')->first();
        if ($admin) {
            $admin->permissions()->syncWithoutDetaching(Permission::whereIn('name', $names)->pluck('id')->all());
        }
    }
}

<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const PERMISSIONS = [
        'rmu.correspondences.create' => 'File an outgoing correspondence (signed letter) to the Records Management Unit and track own requests',
        'rmu.correspondences.view'   => 'View all outgoing correspondences and their delivery/access status (RMU)',
        'rmu.correspondences.send'   => 'Review, return, release and resend outgoing correspondences to parents/guardians (RMU)',
    ];

    // Everyone who can employ a letter request; students/parents never.
    private const NOT_EMPLOYEE_ROLES = ['Student', 'Parent'];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'RMU Correspondence', 'description' => $description]);
        }

        $ids = Permission::whereIn('name', array_keys(self::PERMISSIONS))->pluck('id', 'name');

        Role::whereNotIn('name', self::NOT_EMPLOYEE_ROLES)->get()->each(
            fn (Role $role) => $role->permissions()->syncWithoutDetaching([$ids['rmu.correspondences.create']])
        );

        Role::where('name', 'Records')->first()?->permissions()->syncWithoutDetaching([
            $ids['rmu.correspondences.view'],
            $ids['rmu.correspondences.send'],
        ]);
    }

    public function down(): void
    {
        Permission::whereIn('name', array_keys(self::PERMISSIONS))->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
    }
};

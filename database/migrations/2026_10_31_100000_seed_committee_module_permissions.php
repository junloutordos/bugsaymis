<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const PERMISSIONS = [
        'committees.my'     => 'View own committee seats (self-service baseline for every active employee)',
        'committees.view'   => 'View the full committee catalog, not just own committees',
        'committees.manage' => 'Create, amend, revoke, carry over and delete committees',
    ];

    // Same audience that previously passed the hard-coded role-name check in CommitteeAssignmentController.
    private const GRANTS = [
        'committees.view'   => ['DivisionChief', 'OCD', 'HR'],
        'committees.manage' => ['DivisionChief', 'OCD', 'HR'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Committees', 'description' => $description]);
        }

        foreach (self::GRANTS as $permission => $roles) {
            $id = Permission::where('name', $permission)->value('id');
            foreach ($roles as $roleName) {
                Role::where('name', $roleName)->first()?->permissions()->syncWithoutDetaching([$id]);
            }
        }
    }

    public function down(): void
    {
        Permission::whereIn('name', array_keys(self::PERMISSIONS))->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
    }
};

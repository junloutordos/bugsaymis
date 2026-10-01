<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const PERMISSIONS = [
        'meetings.record' => 'Record or upload a meeting recording',
        'meetings.usage.view' => 'View meeting transcription usage',
        'meetings.settings.manage' => 'Edit meeting budgets; not blocked by quotas',
    ];

    private const GRANTS = [
        'meetings.record' => ['Secretary', 'OCD', 'DivisionChief', 'MIS'],
        'meetings.usage.view' => ['MIS', 'OCD'],
    ];

    public function up(): void
    {
        Role::firstOrCreate(['name' => 'Secretary'], ['description' => 'Records and uploads meetings']);

        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'Meetings', 'description' => $description]);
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
        $secretary = Role::where('name', 'Secretary')->first();
        if ($secretary && ! $secretary->users()->exists()) {
            $secretary->permissions()->detach();
            $secretary->delete();
        }
    }
};

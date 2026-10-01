<?php

namespace Tests\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

trait CreatesMeetingUsers
{
    /** A user whose (throw-away) role grants exactly these permissions. */
    protected function userWithPermissions(array $permissions, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $role = Role::create(['name' => 'T'.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'Meetings'])->id);
        }
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    protected function recorder(array $attributes = []): User
    {
        return $this->userWithPermissions(['meetings.record'], $attributes);
    }

    protected function budgetAdmin(): User
    {
        return $this->userWithPermissions(['meetings.record', 'meetings.usage.view', 'meetings.settings.manage']);
    }
}

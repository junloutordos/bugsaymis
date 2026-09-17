<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserHavingPermissionScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_having_permission_returns_users_with_matching_permission(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);

        $misUser = User::factory()->create();
        $misUser->roles()->attach($role);

        $otherUser = User::factory()->create();

        $ids = User::havingPermission('error-reports.manage')->pluck('id');

        $this->assertTrue($ids->contains($misUser->id));
        $this->assertFalse($ids->contains($otherUser->id));
    }

    public function test_having_permission_includes_administrators_without_explicit_grant(): void
    {
        Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $adminRole = Role::firstOrCreate(['name' => 'Administrator']);

        $admin = User::factory()->create();
        $admin->roles()->attach($adminRole);

        $ids = User::havingPermission('error-reports.manage')->pluck('id');

        $this->assertTrue($ids->contains($admin->id));
    }
}

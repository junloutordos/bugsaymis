<?php

namespace Tests\Feature\Library;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LibraryDashboardAccessTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string $permission): User
    {
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Library', 'description' => $permission]);
        $role = Role::create(['name' => 'LibTest '.$permission]);
        $role->permissions()->attach($perm->id);
        $user = User::factory()->create(['role_id' => $role->id]);
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_viewer_gets_totals_but_no_named_people(): void
    {
        $this->actingAs($this->userWith('library.view'))
            ->get(route('library.dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Library/Dashboard')
                ->where('data.people.top_visitors', [])
                ->has('data.kpis'));
    }

    public function test_user_without_any_library_permission_is_refused(): void
    {
        $this->actingAs(User::factory()->create())->get(route('library.dashboard'))->assertForbidden();
    }
}

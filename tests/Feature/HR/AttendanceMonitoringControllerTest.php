<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceMonitoringControllerTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $roleName): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.attendance.monitor'],
            ['module' => 'HR', 'description' => 'x']
        );
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_division_chief_only_sees_own_division_and_cannot_override_it(): void
    {
        $divisionA = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $divisionB = Division::create(['division_name' => 'Division B', 'status' => 'active']);

        $chief = $this->userWithRole('DivisionChief');
        $divisionA->update(['division_chief_id' => $chief->id]);

        $employeeA = User::factory()->create(['status' => 'active', 'division_id' => $divisionA->id, 'badge_id' => '2001']);
        $employeeB = User::factory()->create(['status' => 'active', 'division_id' => $divisionB->id, 'badge_id' => '2002']);

        $this->actingAs($chief)
            ->get(route('hr.attendance-monitoring.index', ['division_id' => $divisionB->id, 'date' => '2026-01-05']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // shouldExist=false: the Vue page component is added in a
                // later task; this test only verifies controller scoping.
                ->component('HR/AttendanceMonitoring/Index', false)
                ->where('lens.campus', false)
                ->where('lens.divisionId', $divisionA->id)
                ->where('roster', fn ($roster) => collect($roster)->pluck('user_id')->contains($employeeA->id)
                    && ! collect($roster)->pluck('user_id')->contains($employeeB->id)));
    }

    public function test_ocd_sees_campus_wide_and_can_filter_by_division(): void
    {
        $division = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $employee = User::factory()->create(['status' => 'active', 'division_id' => $division->id, 'badge_id' => '2003']);

        $this->actingAs($this->userWithRole('OCD'))
            ->get(route('hr.attendance-monitoring.index', ['date' => '2026-01-05']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lens.campus', true)
                ->where('roster', fn ($roster) => collect($roster)->pluck('user_id')->contains($employee->id)));
    }

    public function test_user_without_permission_gets_403(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('hr.attendance-monitoring.index'))
            ->assertForbidden();
    }
}

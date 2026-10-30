<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployeeFunctionOverviewTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $permission = Permission::firstOrCreate(['name' => 'employee_functions.manage'], ['module' => 'Employee Functions', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    /** @return array{0: User, 1: Division} */
    private function chiefWithDivision(): array
    {
        $chief = User::factory()->create();
        $division = Division::create(['division_name' => 'Div ' . $chief->id, 'division_chief_id' => $chief->id, 'status' => 'active']);

        return [$chief, $division];
    }

    private function makeFn(User $u, string $type, ?float $weight = null, string $label = 'Func'): EmployeeFunction
    {
        return EmployeeFunction::create([
            'user_id' => $u->id, 'function_type' => $type, 'source_type' => 'manual',
            'label' => $label, 'weight_percent' => $weight,
        ]);
    }

    public function test_index_lists_only_scoped_employees_with_counts_and_core_total(): void
    {
        [$chief, $division] = $this->chiefWithDivision();
        $mine = User::factory()->create(['division_id' => $division->id]);
        $other = User::factory()->create();
        $this->makeFn($mine, 'core', 60);
        $this->makeFn($mine, 'core', 40, 'B');
        $this->makeFn($mine, 'support');

        $this->actingAs($chief)->get(route('pm-employee-functions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PerformanceManagement/EmployeeFunctions/Index')
                ->has('employees', 1)
                ->where('employees.0.id', $mine->id)
                ->where('employees.0.core_count', 2)
                ->where('employees.0.support_count', 1)
                ->where('employees.0.core_weight', 100));
    }

    public function test_hr_sees_everyone(): void
    {
        $hr = $this->hr();
        User::factory()->count(3)->create();

        $this->actingAs($hr)->get(route('pm-employee-functions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('employees', 4));
    }

    public function test_user_who_is_not_a_head_gets_403_on_index(): void
    {
        $this->actingAs(User::factory()->create())->get(route('pm-employee-functions.index'))->assertForbidden();
    }

    public function test_out_of_scope_employee_is_403_on_show_store_update_destroy_sync(): void
    {
        [$chief] = $this->chiefWithDivision();
        $outsider = User::factory()->create();
        $function = $this->makeFn($outsider, 'support');

        $this->actingAs($chief);
        $this->get(route('pm-employee-functions.show', $outsider))->assertForbidden();
        $this->post(route('pm-employee-functions.store', $outsider), ['function_type' => 'support', 'label' => 'x'])->assertForbidden();
        $this->put(route('pm-employee-functions.update', [$outsider, $function]), ['label' => 'y'])->assertForbidden();
        $this->delete(route('pm-employee-functions.destroy', [$outsider, $function]))->assertForbidden();
        $this->post(route('pm-employee-functions.sync', $outsider))->assertForbidden();
        $this->assertDatabaseHas('employee_functions', ['id' => $function->id, 'label' => 'Func']);
    }

    public function test_head_can_add_function_for_in_scope_employee(): void
    {
        [$chief, $division] = $this->chiefWithDivision();
        $mine = User::factory()->create(['division_id' => $division->id]);

        $this->actingAs($chief)->post(route('pm-employee-functions.store', $mine), [
            'function_type' => 'support', 'label' => 'Records upkeep',
        ])->assertRedirect();

        $this->assertDatabaseHas('employee_functions', ['user_id' => $mine->id, 'label' => 'Records upkeep']);
    }

    public function test_head_cannot_edit_own_functions(): void
    {
        [$chief, $division] = $this->chiefWithDivision();
        $chief->update(['division_id' => $division->id]);

        $this->actingAs($chief)->post(route('pm-employee-functions.store', $chief), [
            'function_type' => 'support', 'label' => 'Self',
        ])->assertForbidden();
    }

    public function test_bulk_all_is_limited_to_caller_scope(): void
    {
        [$chief, $division] = $this->chiefWithDivision();
        $mine = User::factory()->create(['division_id' => $division->id]);
        $outsider = User::factory()->create();

        $this->actingAs($chief)->post(route('pm-employee-functions.bulk-store'), [
            'scope' => 'all', 'label' => 'Bulk support',
        ])->assertRedirect();

        $this->assertDatabaseHas('employee_functions', ['user_id' => $mine->id, 'label' => 'Bulk support']);
        $this->assertDatabaseMissing('employee_functions', ['user_id' => $outsider->id, 'label' => 'Bulk support']);
        $this->assertDatabaseMissing('employee_functions', ['user_id' => $chief->id, 'label' => 'Bulk support']);
    }

    public function test_bulk_skips_duplicates_in_scope(): void
    {
        [$chief, $division] = $this->chiefWithDivision();
        $mine = User::factory()->create(['division_id' => $division->id]);
        $this->makeFn($mine, 'support', null, 'Bulk support');

        $this->actingAs($chief)->post(route('pm-employee-functions.bulk-store'), [
            'scope' => 'selected', 'user_ids' => [$mine->id], 'label' => 'Bulk support',
        ]);

        $this->assertSame(1, EmployeeFunction::where('user_id', $mine->id)->where('label', 'Bulk support')->count());
    }

    public function test_filters_by_office_and_no_functions(): void
    {
        $hr = $this->hr();
        $office = Office::create(['name' => 'Records', 'division_id' => null]);
        $a = User::factory()->create(['office_id' => $office->id]);
        $b = User::factory()->create(['office_id' => $office->id]);
        $this->makeFn($a, 'support');

        $this->actingAs($hr)->get(route('pm-employee-functions.index', ['office_id' => $office->id, 'no_functions' => 1]))
            ->assertInertia(fn (Assert $page) => $page->has('employees', 1)->where('employees.0.id', $b->id));
    }

    public function test_legacy_hr_routes_still_work_for_hr(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();

        $this->actingAs($hr)->get(route('employee-functions.index', $employee))->assertOk();
    }
}

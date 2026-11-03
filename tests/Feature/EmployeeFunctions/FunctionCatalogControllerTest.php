<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionCatalog;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PmFunctionCatalogPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FunctionCatalogControllerTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perms = collect(['employee_functions.manage', 'pm.function_catalog.manage'])->map(
            fn ($n) => Permission::firstOrCreate(['name' => $n], ['module' => 'Employee Functions', 'description' => 'x'])->id
        );
        $role->permissions()->syncWithoutDetaching($perms->all());
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function chief(): array
    {
        $chief = User::factory()->create();
        $division = Division::create(['division_name' => 'D' . $chief->id, 'division_chief_id' => $chief->id, 'status' => 'active']);

        return [$chief, $division];
    }

    private function payload(array $over = []): array
    {
        return $over + ['function_type' => 'support', 'label' => 'Records upkeep'];
    }

    public function test_only_hr_can_create_update_and_retire(): void
    {
        [$chief] = $this->chief();
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'x']);

        $this->actingAs($chief);
        $this->post(route('pm-function-catalog.store'), $this->payload())->assertForbidden();
        $this->put(route('pm-function-catalog.update', $entry), $this->payload())->assertForbidden();
        $this->delete(route('pm-function-catalog.destroy', $entry))->assertForbidden();

        $this->actingAs($this->hr());
        $this->post(route('pm-function-catalog.store'), $this->payload())->assertRedirect();
        $this->put(route('pm-function-catalog.update', $entry), $this->payload(['label' => 'renamed']))->assertRedirect();
        $this->delete(route('pm-function-catalog.destroy', $entry))->assertRedirect();

        $this->assertSame('renamed', $entry->fresh()->label);
        $this->assertFalse($entry->fresh()->is_active);
    }

    public function test_validation_core_needs_weight_and_categories_must_match_applies_to(): void
    {
        $this->actingAs($this->hr());

        $this->post(route('pm-function-catalog.store'), $this->payload(['function_type' => 'core']))
            ->assertSessionHasErrors('default_weight_percent');
        // Non-Teaching (the default) cannot carry a Teaching category
        $this->post(route('pm-function-catalog.store'), $this->payload(['emp_categories' => ['Plantilla Teaching']]))
            ->assertSessionHasErrors('emp_categories');
        $this->post(route('pm-function-catalog.store'), $this->payload(['applies_to' => 'teaching', 'emp_categories' => ['COS Non Teaching']]))
            ->assertSessionHasErrors('emp_categories');
        $this->post(route('pm-function-catalog.store'), $this->payload(['emp_categories' => ['Not a category']]))
            ->assertSessionHasErrors('emp_categories.0');
    }

    public function test_core_entries_cannot_apply_to_teaching_but_support_entries_can(): void
    {
        $this->actingAs($this->hr());

        foreach (['teaching', 'both'] as $appliesTo) {
            $this->post(route('pm-function-catalog.store'), $this->payload(['function_type' => 'core', 'default_weight_percent' => 20, 'applies_to' => $appliesTo]))
                ->assertSessionHasErrors('applies_to');
        }

        $this->post(route('pm-function-catalog.store'), $this->payload(['label' => 'Teaching support', 'applies_to' => 'teaching', 'emp_categories' => ['COS Teaching']]))
            ->assertSessionHasNoErrors();
        $this->post(route('pm-function-catalog.store'), $this->payload(['label' => 'Everyone', 'applies_to' => 'both']))
            ->assertSessionHasNoErrors();
        $this->post(route('pm-function-catalog.store'), $this->payload(['label' => 'Default scope']))
            ->assertSessionHasNoErrors();

        $this->assertSame('teaching', EmployeeFunctionCatalog::where('label', 'Teaching support')->value('applies_to'));
        $this->assertSame('both', EmployeeFunctionCatalog::where('label', 'Everyone')->value('applies_to'));
        $this->assertSame('non_teaching', EmployeeFunctionCatalog::where('label', 'Default scope')->value('applies_to'));
    }

    public function test_division_chief_can_preview_and_apply_only_in_scope(): void
    {
        [$chief, $division] = $this->chief();
        $mine = User::factory()->create(['division_id' => $division->id, 'emp_category' => 'Plantilla Non-Teaching']);
        $outsider = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Filing']);

        $this->actingAs($chief)->postJson(route('pm-function-catalog.preview', $entry))
            ->assertOk()->assertJsonPath('add', 1);
        $this->post(route('pm-function-catalog.apply', $entry))->assertRedirect();

        $this->assertDatabaseHas('employee_functions', ['user_id' => $mine->id, 'label' => 'Filing', 'catalog_id' => $entry->id]);
        $this->assertDatabaseMissing('employee_functions', ['user_id' => $outsider->id, 'label' => 'Filing']);
    }

    public function test_plain_users_cannot_apply(): void
    {
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Filing']);

        $this->actingAs(User::factory()->create())->post(route('pm-function-catalog.apply', $entry))->assertForbidden();
    }

    public function test_academic_unit_head_applies_teaching_support_entries_to_their_own_unit_only(): void
    {
        $head = User::factory()->create();
        $year = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]);
        $unit = AcademicUnit::create(['school_year_id' => $year->id, 'code' => 'AU', 'name' => 'U', 'head_user_id' => $head->id, 'is_active' => true]);
        $other = AcademicUnit::create(['school_year_id' => $year->id, 'code' => 'AU2', 'name' => 'U2', 'is_active' => true]);
        $mine = User::factory()->create(['academic_unit_id' => $unit->id, 'emp_category' => 'Plantilla Teaching']);
        $theirs = User::factory()->create(['academic_unit_id' => $other->id, 'emp_category' => 'Plantilla Teaching']);

        $teaching = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Advising', 'applies_to' => 'teaching']);
        $nonTeaching = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Filing']);

        $this->actingAs($head)->post(route('pm-function-catalog.apply', $nonTeaching))->assertForbidden();
        $this->post(route('pm-function-catalog.preview', $nonTeaching))->assertForbidden();

        $this->post(route('pm-function-catalog.apply', $teaching))->assertRedirect();
        $this->assertDatabaseHas('employee_functions', ['user_id' => $mine->id, 'label' => 'Advising', 'function_type' => 'support', 'catalog_id' => $teaching->id]);
        $this->assertDatabaseMissing('employee_functions', ['user_id' => $theirs->id, 'label' => 'Advising']);
    }

    public function test_retired_entry_cannot_be_applied(): void
    {
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Filing', 'is_active' => false]);

        $this->actingAs($this->hr())->post(route('pm-function-catalog.apply', $entry))->assertStatus(422);
    }

    public function test_index_shows_division_chief_every_entry_and_academic_unit_head_only_teaching_ones(): void
    {
        EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Filing']);
        EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Advising', 'applies_to' => 'teaching']);
        EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Campus duty', 'applies_to' => 'both']);
        EmployeeFunctionCatalog::create(['function_type' => 'core', 'label' => 'Records', 'default_weight_percent' => 20]);
        [$chief] = $this->chief();

        $this->actingAs($chief)->get(route('pm-employee-functions.index'))
            ->assertInertia(fn (Assert $p) => $p->where('canUseCatalogue', true)->has('catalogue', 4)->where('canManageCatalogue', false));

        $head = User::factory()->create();
        $year = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]);
        AcademicUnit::create(['school_year_id' => $year->id, 'code' => 'AU', 'name' => 'U', 'head_user_id' => $head->id, 'is_active' => true]);

        $this->actingAs($head)->get(route('pm-employee-functions.index'))
            ->assertInertia(fn (Assert $p) => $p->where('canUseCatalogue', true)->has('catalogue', 2)
                ->where('catalogue.0.label', 'Advising')->where('catalogue.1.label', 'Campus duty'));
    }

    public function test_function_type_cannot_change_once_applied_to_employees(): void
    {
        $hr = $this->hr();
        User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'core', 'label' => 'Records', 'default_weight_percent' => 25]);
        $this->actingAs($hr)->post(route('pm-function-catalog.apply', $entry));
        $this->assertGreaterThan(0, EmployeeFunction::where('catalog_id', $entry->id)->count());

        $this->put(route('pm-function-catalog.update', $entry), $this->payload(['function_type' => 'support', 'label' => 'Records']))
            ->assertSessionHasErrors('function_type');

        $this->assertSame('core', $entry->fresh()->function_type);
    }

    public function test_function_type_can_change_before_any_application(): void
    {
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'core', 'label' => 'Records', 'default_weight_percent' => 25]);

        $this->actingAs($this->hr())->put(route('pm-function-catalog.update', $entry), $this->payload(['label' => 'Records']))
            ->assertSessionHasNoErrors();

        $this->assertSame('support', $entry->fresh()->function_type);
    }

    public function test_updating_a_retired_entry_does_not_reactivate_it(): void
    {
        $entry = EmployeeFunctionCatalog::create(['function_type' => 'support', 'label' => 'Old', 'is_active' => false]);

        $this->actingAs($this->hr())->put(route('pm-function-catalog.update', $entry), $this->payload(['label' => 'Old renamed']));

        $this->assertFalse($entry->fresh()->is_active);
    }

    public function test_seeder_grants_hr_the_manage_permission_idempotently(): void
    {
        $hr = Role::create(['name' => 'HR']);

        $this->seed(PmFunctionCatalogPermissionSeeder::class);
        $this->seed(PmFunctionCatalogPermissionSeeder::class);

        $this->assertSame(1, Permission::where('name', 'pm.function_catalog.manage')->count());
        $this->assertTrue($hr->permissions()->where('name', 'pm.function_catalog.manage')->exists());
    }
}

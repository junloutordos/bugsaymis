<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionCatalog;
use App\Models\EmployeeFunctionSyncDismissal;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\FunctionCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunctionCatalogServiceTest extends TestCase
{
    use RefreshDatabase;

    private FunctionCatalogService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(FunctionCatalogService::class);
    }

    private function hr(): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $permission = Permission::firstOrCreate(['name' => 'employee_functions.manage'], ['module' => 'Employee Functions', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function nonTeaching(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['emp_category' => 'Plantilla Non-Teaching', 'position' => 'Administrative Aide']);
    }

    private function entry(array $attrs = []): EmployeeFunctionCatalog
    {
        return EmployeeFunctionCatalog::create($attrs + [
            'function_type' => 'support', 'label' => 'Records upkeep', 'is_active' => true,
        ]);
    }

    public function test_targets_match_position_office_division_category(): void
    {
        $office = Office::create(['name' => 'Records']);
        $match = $this->nonTeaching(['office_id' => $office->id]);
        $wrongOffice = $this->nonTeaching(['office_id' => Office::create(['name' => 'Other'])->id]);
        $wrongPosition = $this->nonTeaching(['office_id' => $office->id, 'position' => 'Driver']);
        $cos = $this->nonTeaching(['office_id' => $office->id, 'emp_category' => 'COS Non Teaching']);

        $entry = $this->entry([
            'positions' => ['Administrative Aide'], 'office_ids' => [$office->id],
            'emp_categories' => ['Plantilla Non-Teaching'],
        ]);

        $ids = $this->service->targets($entry, $this->hr())->pluck('id');

        $this->assertTrue($ids->contains($match->id));
        $this->assertFalse($ids->contains($wrongOffice->id));
        $this->assertFalse($ids->contains($wrongPosition->id));
        $this->assertFalse($ids->contains($cos->id));
    }

    public function test_empty_rules_target_all_non_teaching_but_never_teaching(): void
    {
        $nonTeaching = $this->nonTeaching();
        $teaching = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $uncategorised = User::factory()->create(['emp_category' => null]);

        $ids = $this->service->targets($this->entry(), $this->hr())->pluck('id');

        $this->assertTrue($ids->contains($nonTeaching->id));
        $this->assertFalse($ids->contains($teaching->id));
        $this->assertFalse($ids->contains($uncategorised->id));
    }

    public function test_teaching_entry_targets_teaching_categories_and_faculty_but_not_non_teaching(): void
    {
        $facultyRole = Role::firstOrCreate(['name' => 'Faculty']);
        $year = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]);
        $unit = AcademicUnit::create(['school_year_id' => $year->id, 'code' => 'AU1', 'name' => 'Unit', 'is_active' => true]);
        $plantilla = User::factory()->create(['emp_category' => 'Plantilla Teaching', 'academic_unit_id' => $unit->id]);
        $plantilla->roles()->attach($facultyRole->id);
        $cos = User::factory()->create(['emp_category' => 'COS Teaching']);
        $nonTeaching = $this->nonTeaching();

        $ids = $this->service->targets($this->entry(['applies_to' => 'teaching']), $this->hr())->pluck('id');
        $this->assertEqualsCanonicalizing([$plantilla->id, $cos->id], $ids->all());

        $onlyCos = $this->service->targets($this->entry(['applies_to' => 'teaching', 'emp_categories' => ['COS Teaching']]), $this->hr())->pluck('id');
        $this->assertSame([$cos->id], $onlyCos->all());

        // a Non-Teaching category on a teaching entry is ignored rather than widening the target
        $stray = $this->service->targets($this->entry(['applies_to' => 'teaching', 'emp_categories' => ['Plantilla Non-Teaching']]), $this->hr());
        $this->assertFalse($stray->pluck('id')->contains($nonTeaching->id));
    }

    public function test_both_entry_reaches_teaching_and_non_teaching(): void
    {
        $teaching = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $nonTeaching = $this->nonTeaching();
        $uncategorised = User::factory()->create(['emp_category' => null]);

        $ids = $this->service->targets($this->entry(['applies_to' => 'both']), $this->hr())->pluck('id');

        $this->assertTrue($ids->contains($teaching->id));
        $this->assertTrue($ids->contains($nonTeaching->id));
        $this->assertFalse($ids->contains($uncategorised->id));
    }

    public function test_core_entry_never_reaches_teaching_even_if_marked_teaching(): void
    {
        $teaching = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $nonTeaching = $this->nonTeaching();
        $entry = $this->entry(['function_type' => 'core', 'default_weight_percent' => 30, 'applies_to' => 'both']);

        $ids = $this->service->targets($entry, $this->hr())->pluck('id');

        $this->assertTrue($ids->contains($nonTeaching->id));
        $this->assertFalse($ids->contains($teaching->id));
    }

    public function test_teaching_support_apply_skips_a_function_already_synced_from_faculty_loading(): void
    {
        $hr = $this->hr();
        $teacher = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        EmployeeFunction::create(['user_id' => $teacher->id, 'function_type' => 'support', 'source_type' => 'load_assignment', 'sync_source_key' => 'committee_assignment:9', 'label' => 'Records upkeep']);
        $fresh = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $entry = $this->entry(['applies_to' => 'teaching']);

        $result = $this->service->apply($entry, $hr);

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, EmployeeFunction::where('user_id', $teacher->id)->count());
        $row = EmployeeFunction::where('user_id', $fresh->id)->firstOrFail();
        $this->assertSame('support', $row->function_type);
        $this->assertSame('auto', $row->weight_mode);
        $this->assertSame($entry->id, $row->catalog_id);
    }

    public function test_faculty_and_academic_unit_employees_are_excluded(): void
    {
        $facultyRole = Role::firstOrCreate(['name' => 'Faculty']);
        $faculty = $this->nonTeaching();
        $faculty->roles()->attach($facultyRole->id);
        $year = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]);
        $unit = AcademicUnit::create(['school_year_id' => $year->id, 'code' => 'AU1', 'name' => 'Unit', 'is_active' => true]);
        $inUnit = $this->nonTeaching(['academic_unit_id' => $unit->id]);

        $ids = $this->service->targets($this->entry(), $this->hr())->pluck('id');

        $this->assertFalse($ids->contains($faculty->id));
        $this->assertFalse($ids->contains($inUnit->id));
    }

    public function test_targets_limited_to_actor_scope(): void
    {
        $chief = User::factory()->create();
        $division = Division::create(['division_name' => 'D', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $mine = $this->nonTeaching(['division_id' => $division->id]);
        $outsider = $this->nonTeaching();

        $ids = $this->service->targets($this->entry(), $chief)->pluck('id');

        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($outsider->id));
    }

    public function test_apply_creates_rows_with_catalog_id_plans_and_creator(): void
    {
        $hr = $this->hr();
        $employee = $this->nonTeaching();
        $entry = $this->entry(['function_type' => 'core', 'default_weight_percent' => 60, 'output_outcome' => 'Filed records']);

        $result = $this->service->apply($entry, $hr);

        $this->assertSame(1, $result['created']);
        $row = EmployeeFunction::where('user_id', $employee->id)->firstOrFail();
        $this->assertSame($entry->id, $row->catalog_id);
        $this->assertSame('core', $row->function_type);
        $this->assertEquals(60, $row->weight_percent);
        $this->assertSame('Filed records', $row->output_outcome);
        $this->assertSame($hr->id, $row->created_by);
    }

    public function test_duplicate_label_and_type_is_skipped_and_two_rules_give_one_row(): void
    {
        $hr = $this->hr();
        $employee = $this->nonTeaching();
        EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'support', 'source_type' => 'manual', 'label' => 'RECORDS UPKEEP']);
        $a = $this->entry();
        $b = $this->entry(['label' => 'Second', 'office_ids' => []]);

        $first = $this->service->apply($a, $hr);
        $this->service->apply($b, $hr);
        $this->service->apply($b, $hr);

        $this->assertSame(0, $first['created']);
        $this->assertSame(1, $first['skipped']);
        $this->assertSame(1, EmployeeFunction::where('user_id', $employee->id)->where('label', 'Second')->count());
    }

    public function test_core_overflow_employee_is_blocked_reported_and_nothing_saved(): void
    {
        $hr = $this->hr();
        $employee = $this->nonTeaching(['name' => 'Over Budget']);
        EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Existing', 'weight_percent' => 70]);
        $entry = $this->entry(['function_type' => 'core', 'label' => 'New core', 'default_weight_percent' => 40]);

        $preview = $this->service->preview($entry, $hr);
        $result = $this->service->apply($entry, $hr);

        $this->assertSame($employee->id, $preview['blocked'][0]['user_id']);
        $this->assertEquals(110, $preview['blocked'][0]['core_total']);
        $this->assertSame(0, $result['created']);
        $this->assertDatabaseMissing('employee_functions', ['user_id' => $employee->id, 'label' => 'New core']);
    }

    public function test_core_that_does_not_reach_100_is_a_warning_not_a_block(): void
    {
        $hr = $this->hr();
        $employee = $this->nonTeaching();
        $entry = $this->entry(['function_type' => 'core', 'default_weight_percent' => 40]);

        $preview = $this->service->preview($entry, $hr);

        $this->assertSame([], $preview['blocked']);
        $this->assertSame($employee->id, $preview['warnings'][0]['user_id']);
        $this->assertEquals(40, $preview['warnings'][0]['core_total']);
        $this->assertSame(1, $preview['add']);
    }

    public function test_reapply_updates_label_outcome_but_keeps_hand_edited_weight(): void
    {
        $hr = $this->hr();
        $employee = $this->nonTeaching();
        $entry = $this->entry(['function_type' => 'core', 'label' => 'Records', 'default_weight_percent' => 60]);
        $this->service->apply($entry, $hr);
        EmployeeFunction::where('catalog_id', $entry->id)->update(['weight_percent' => 80]);
        $entry->update(['label' => 'Records Management', 'output_outcome' => 'Updated outcome']);

        $result = $this->service->apply($entry, $hr);

        $this->assertSame(1, $result['updated']);
        $row = EmployeeFunction::where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('Records Management', $row->label);
        $this->assertSame('Updated outcome', $row->output_outcome);
        $this->assertEquals(80, $row->weight_percent);
    }

    public function test_deleted_catalogue_row_is_not_recreated_on_reapply(): void
    {
        $hr = $this->hr();
        $employee = $this->nonTeaching();
        $entry = $this->entry();
        $this->service->apply($entry, $hr);

        $this->actingAs($hr)->delete(route('employee-functions.destroy', [$employee, EmployeeFunction::firstOrFail()]));

        $this->assertDatabaseHas('employee_function_sync_dismissals', ['user_id' => $employee->id, 'sync_source_key' => 'catalog:' . $entry->id]);
        $result = $this->service->apply($entry, $hr);
        $this->assertSame(0, $result['created']);
        $this->assertSame(0, EmployeeFunction::where('user_id', $employee->id)->count());
    }
}

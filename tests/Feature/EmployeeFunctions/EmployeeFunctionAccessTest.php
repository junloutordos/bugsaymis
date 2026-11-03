<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\EmployeeFunctionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeFunctionAccessTest extends TestCase
{
    use RefreshDatabase;

    private EmployeeFunctionAccess $access;

    protected function setUp(): void
    {
        parent::setUp();
        $this->access = new EmployeeFunctionAccess();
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

    private function division(User $chief): Division
    {
        return Division::create(['division_name' => 'Div ' . $chief->id, 'division_chief_id' => $chief->id, 'status' => 'active']);
    }

    private function office(?User $head = null, ?Division $division = null): Office
    {
        return Office::create([
            'name' => 'Office ' . uniqid(),
            'division_id' => $division?->id,
            'unit_head' => $head?->id,
        ]);
    }

    private function academicUnit(User $head): AcademicUnit
    {
        $year = SchoolYear::firstOrCreate(
            ['name' => '2026-2027'],
            ['start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true]
        );

        return AcademicUnit::create([
            'school_year_id' => $year->id,
            'code' => 'AU' . $head->id, 'name' => 'Unit ' . $head->id,
            'head_user_id' => $head->id, 'is_active' => true,
        ]);
    }

    public function test_hr_sees_all_employees_and_is_unrestricted(): void
    {
        $hr = $this->hr();
        $a = User::factory()->create();
        $b = User::factory()->create();

        $this->assertNull($this->access->employeeIdsFor($hr));
        $this->assertTrue($this->access->scopedQuery($hr)->whereKey([$a->id, $b->id])->count() === 2);
        $this->assertTrue($this->access->canManage($hr, $a));
    }

    public function test_division_chief_sees_only_own_division(): void
    {
        $chief = User::factory()->create();
        $division = $this->division($chief);
        $mine = User::factory()->create(['division_id' => $division->id]);
        $other = User::factory()->create(['division_id' => $this->division(User::factory()->create())->id]);

        $ids = $this->access->employeeIdsFor($chief);

        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($other->id));
        $this->assertTrue($this->access->canManage($chief, $mine));
        $this->assertFalse($this->access->canManage($chief, $other));
    }

    public function test_unit_head_sees_only_own_office(): void
    {
        $head = User::factory()->create();
        $office = $this->office($head);
        $mine = User::factory()->create(['office_id' => $office->id]);
        $other = User::factory()->create(['office_id' => $this->office()->id]);

        $ids = $this->access->employeeIdsFor($head);

        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($other->id));
    }

    public function test_academic_unit_head_sees_only_own_unit(): void
    {
        $head = User::factory()->create();
        $unit = $this->academicUnit($head);
        $mine = User::factory()->create(['academic_unit_id' => $unit->id]);
        $other = User::factory()->create(['academic_unit_id' => $this->academicUnit(User::factory()->create())->id]);

        $ids = $this->access->employeeIdsFor($head);

        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($other->id));
        $this->assertTrue($this->access->isHead($head));
    }

    public function test_multi_role_head_gets_union_of_scopes(): void
    {
        $user = User::factory()->create();
        $division = $this->division($user);
        $office = $this->office($user);
        $inDivision = User::factory()->create(['division_id' => $division->id]);
        $inOffice = User::factory()->create(['office_id' => $office->id]);
        $neither = User::factory()->create();

        $ids = $this->access->employeeIdsFor($user);

        $this->assertTrue($ids->contains($inDivision->id));
        $this->assertTrue($ids->contains($inOffice->id));
        $this->assertFalse($ids->contains($neither->id));
    }

    public function test_head_cannot_manage_self_but_hr_can(): void
    {
        $chief = User::factory()->create();
        $division = $this->division($chief);
        $chief->update(['division_id' => $division->id]);

        $this->assertFalse($this->access->canManage($chief, $chief));

        $hr = $this->hr();
        $hr->update(['division_id' => $division->id]);
        $this->assertTrue($this->access->canManage($hr, $hr));
    }

    public function test_unrelated_user_sees_nobody_and_is_not_a_head(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->assertFalse($this->access->isHead($user));
        $this->assertCount(0, $this->access->employeeIdsFor($user));
        $this->assertFalse($this->access->canManage($user, $other));
    }

    public function test_catalogue_entries_by_head_type(): void
    {
        $chief = User::factory()->create();
        $this->division($chief);
        $head = User::factory()->create();
        $this->academicUnit($head);
        $plain = User::factory()->create();

        $this->assertSame(['non_teaching', 'teaching', 'both'], $this->access->catalogueAppliesTo($chief));
        $this->assertSame(['teaching', 'both'], $this->access->catalogueAppliesTo($head));
        $this->assertSame([], $this->access->catalogueAppliesTo($plain));
        $this->assertTrue($this->access->canUseCatalogue($head));
        $this->assertFalse($this->access->canUseCatalogue($plain));

        $teachingSupport = new \App\Models\EmployeeFunctionCatalog(['function_type' => 'support', 'applies_to' => 'teaching']);
        $nonTeaching = new \App\Models\EmployeeFunctionCatalog(['function_type' => 'support', 'applies_to' => 'non_teaching']);
        $coreMarkedTeaching = new \App\Models\EmployeeFunctionCatalog(['function_type' => 'core', 'applies_to' => 'both']);

        $this->assertTrue($this->access->canApplyCatalogueEntry($head, $teachingSupport));
        $this->assertFalse($this->access->canApplyCatalogueEntry($head, $nonTeaching));
        $this->assertFalse($this->access->canApplyCatalogueEntry($head, $coreMarkedTeaching));
        $this->assertTrue($this->access->canApplyCatalogueEntry($chief, $nonTeaching));
    }

    public function test_inactive_employees_are_excluded_from_scope(): void
    {
        $chief = User::factory()->create();
        $division = $this->division($chief);
        $inactive = User::factory()->create(['division_id' => $division->id, 'status' => 'inactive']);

        $this->assertFalse($this->access->employeeIdsFor($chief)->contains($inactive->id));
    }

    public function test_inactive_division_or_academic_unit_gives_no_scope(): void
    {
        $chief = User::factory()->create();
        $division = $this->division($chief);
        $division->update(['status' => 'not_active']);
        $inDivision = User::factory()->create(['division_id' => $division->id]);

        $head = User::factory()->create();
        $unit = $this->academicUnit($head);
        $unit->update(['is_active' => false]);
        $inUnit = User::factory()->create(['academic_unit_id' => $unit->id]);

        foreach ([$chief, $head] as $actor) {
            $this->assertFalse($this->access->isHead($actor));
            $this->assertFalse($this->access->canAccessPage($actor));
            $this->assertFalse($this->access->canUseCatalogue($actor));
            $this->assertCount(0, $this->access->employeeIdsFor($actor));
        }
        $this->assertFalse($this->access->canManage($chief, $inDivision));
        $this->assertFalse($this->access->canManage($head, $inUnit));
    }
}

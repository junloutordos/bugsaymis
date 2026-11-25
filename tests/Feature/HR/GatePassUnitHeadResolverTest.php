<?php

namespace Tests\Feature\HR;

use App\Models\HR\EmployeeUnitAssignment;
use App\Models\HR\UnitHead;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\User;
use App\Services\HR\GatePassUnitHeadResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GatePassUnitHeadResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): GatePassUnitHeadResolver
    {
        return app(GatePassUnitHeadResolver::class);
    }

    /** Puts $employee in a new organizational unit headed by $head (HR module data). */
    private function hrUnit(User $employee, User $head, array $headAttrs = []): OrganizationalUnit
    {
        $unit = OrganizationalUnit::create(['code' => 'U'.uniqid(), 'name' => 'Unit '.uniqid(), 'type' => 'unit', 'is_active' => true]);
        EmployeeUnitAssignment::create([
            'user_id' => $employee->id, 'organizational_unit_id' => $unit->id, 'is_primary' => true,
            'assignment_type' => 'organic', 'effective_date' => '2026-01-01',
        ]);
        UnitHead::create(array_merge([
            'organizational_unit_id' => $unit->id, 'user_id' => $head->id, 'designation_title' => 'Unit Head',
            'is_current' => true, 'effective_date' => '2026-01-01',
        ], $headAttrs));

        return $unit;
    }

    public function test_resolves_hr_unit_head_of_the_primary_unit(): void
    {
        $employee = User::factory()->create();
        $head = User::factory()->create();
        $this->hrUnit($employee, $head);

        $this->assertSame($head->id, $this->resolver()->for($employee)?->id);
    }

    public function test_falls_back_to_the_office_unit_head(): void
    {
        $head = User::factory()->create();
        $office = Office::create(['name' => 'Records', 'unit_head' => $head->id]);
        $employee = User::factory()->create(['office_id' => $office->id]);

        $this->assertSame($head->id, $this->resolver()->for($employee)?->id);
    }

    public function test_hr_unit_head_wins_over_the_office_unit_head(): void
    {
        $officeHead = User::factory()->create();
        $hrHead = User::factory()->create();
        $office = Office::create(['name' => 'Records', 'unit_head' => $officeHead->id]);
        $employee = User::factory()->create(['office_id' => $office->id]);
        $this->hrUnit($employee, $hrHead);

        $this->assertSame($hrHead->id, $this->resolver()->for($employee)?->id);
    }

    public function test_returns_null_when_there_is_no_unit_head(): void
    {
        $this->assertNull($this->resolver()->for(User::factory()->create()));
    }

    public function test_ignores_an_inactive_unit_head(): void
    {
        $employee = User::factory()->create();
        $head = User::factory()->create(['status' => 'inactive']);
        $this->hrUnit($employee, $head);

        $this->assertNull($this->resolver()->for($employee));
    }

    public function test_ended_designation_does_not_count(): void
    {
        $employee = User::factory()->create();
        $head = User::factory()->create();
        $this->hrUnit($employee, $head, ['is_current' => false, 'end_date' => '2026-06-30']);

        $this->assertNull($this->resolver()->for($employee));
    }

    public function test_employee_who_is_their_own_unit_head_has_none(): void
    {
        $employee = User::factory()->create();
        $this->hrUnit($employee, $employee);

        $this->assertNull($this->resolver()->for($employee));
    }
}

<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaScopeTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'Staff', ?Division $division = null, array $permissions = []): User
    {
        $u = User::factory()->create(['status' => 'active', 'account_type' => 'employee', 'division_id' => $division?->id]);
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $p) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p])->id]);
        }
        $u->roles()->syncWithoutDetaching([$r->id]);

        return $u->fresh();
    }

    private function division(string $name): Division
    {
        return Division::create(['division_name' => $name, 'status' => 'active']);
    }

    public function test_administrator_and_ocd_see_the_whole_campus(): void
    {
        $scope = app(DynaScope::class);

        $this->assertSame('all', $scope->level($this->user('Administrator')));
        $this->assertSame('all', $scope->level($this->user('OCD')));
    }

    public function test_division_chief_and_cid_chief_are_limited_to_their_division(): void
    {
        $cid = $this->division('CID');
        $other = $this->division('Admin');
        $chief = $this->user('DivisionChief', $cid);
        $cidChief = $this->user('CID Chief', $cid);
        $cid->update(['division_chief_id' => $chief->id]);
        $mine = $this->user('Staff', $cid);
        $theirs = $this->user('Staff', $other);

        $scope = app(DynaScope::class);

        $this->assertSame('division', $scope->level($chief));
        $this->assertSame('division', $scope->level($cidChief));
        $ids = User::query()->tap(fn ($q) => $scope->applyToUsers($q, $chief))->pluck('id')->all();
        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($theirs->id, $ids);
    }

    public function test_a_division_chief_who_heads_two_divisions_sees_both(): void
    {
        $a = $this->division('A');
        $b = $this->division('B');
        $chief = $this->user('DivisionChief', $a);
        $b->update(['division_chief_id' => $chief->id]);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], app(DynaScope::class)->divisionIds($chief));
    }

    public function test_everyone_else_sees_only_their_own_unless_a_module_permission_widens_it(): void
    {
        $scope = app(DynaScope::class);
        $staff = $this->user('Staff');
        $hr = $this->user('HR', null, ['hr.employees.manage']);

        $this->assertSame('own', $scope->level($staff));
        $this->assertSame('own', $scope->level($hr));
        $this->assertSame('all', $scope->level($hr, 'hr.employees.manage'));
        $this->assertSame('own', $scope->level($staff, 'hr.employees.manage'));
        $ids = User::query()->tap(fn ($q) => $scope->applyToUsers($q, $staff))->pluck('id')->all();
        $this->assertSame([$staff->id], $ids);
    }

    public function test_a_chief_stays_in_their_division_even_when_their_role_holds_the_manage_permission(): void
    {
        $div = $this->division('CID');
        $chief = $this->user('DivisionChief', $div, ['hr.employees.manage']);

        $this->assertSame('division', app(DynaScope::class)->level($chief, 'hr.employees.manage'));
    }

    public function test_the_scope_has_a_plain_label_for_answers(): void
    {
        $div = $this->division('Curriculum and Instruction Division');
        $scope = app(DynaScope::class);

        $this->assertSame('the whole campus', $scope->label($this->user('OCD')));
        $this->assertSame('Curriculum and Instruction Division', $scope->label($this->user('DivisionChief', $div)));
        $this->assertSame('your own records', $scope->label($this->user('Staff')));
    }

    public function test_ocd_is_offered_the_permission_gated_read_tools_and_a_plain_role_is_not(): void
    {
        $registry = app(\App\Services\Atlas\Dyna\DynaToolRegistry::class);
        $ocd = $this->user('OCD');
        $staff = $this->user('Staff');

        foreach (['get_dtr_summary', 'get_attendance_monitoring', 'get_wfh_monitoring', 'get_online_punch_monitoring', 'get_employee_info', 'get_faculty_loads', 'get_student_info'] as $tool) {
            $this->assertContains($tool, $registry->forUser($ocd)->toolNames(), "OCD should have {$tool}");
            $this->assertNotContains($tool, $registry->forUser($staff)->toolNames(), "staff should not have {$tool}");
        }
    }

    public function test_allows_is_true_for_campus_wide_roles_without_the_permission_and_false_for_others(): void
    {
        $scope = app(DynaScope::class);

        $this->assertTrue($scope->allows($this->user('OCD'), 'hr.employees.manage'));
        $this->assertTrue($scope->allows($this->user('Administrator'), 'hr.employees.manage'));
        $this->assertFalse($scope->allows($this->user('Staff'), 'hr.employees.manage'));
        $this->assertTrue($scope->allows($this->user('HR', null, ['hr.employees.manage']), 'hr.employees.manage'));
    }
}

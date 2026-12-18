<?php

namespace Tests\Feature\IHeat;

use App\Models\Committee;
use App\Models\HR\HazardSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IHeat\IHeatAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class IHeatAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active'], $attrs));
    }

    private function employee(array $attrs = []): User
    {
        return $this->user(array_merge(['emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999)], $attrs));
    }

    private function withPermissions(User $user, array $names): User
    {
        $role = Role::create(['name' => 'R_'.uniqid()]);
        foreach ($names as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id);
        }
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function seat(User $chair, User $member): void
    {
        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $chair->id]);
        $committee->members()->attach($member->id, ['role' => 'member']);
        HazardSetting::create(['committee_id' => $committee->id]);
    }

    private function access(): IHeatAccess
    {
        return app(IHeatAccess::class);
    }

    public function test_permissions_are_created_and_inherited_from_hazard_roles(): void
    {
        foreach (['iheat.view', 'iheat.review', 'iheat.manage'] as $name) {
            $this->assertTrue(Permission::where('name', $name)->exists(), $name);
        }
    }

    public function test_plantilla_employee_can_self_assess_but_nothing_else(): void
    {
        $employee = $this->employee();

        $this->assertTrue($this->access()->canSelfAssess($employee));
        $this->assertFalse($this->access()->canReview($employee));
        $this->assertFalse($this->access()->canManage($employee));
        $this->assertTrue($this->access()->canView($employee));
    }

    public function test_user_outside_the_roster_has_no_access(): void
    {
        $student = $this->user(['emp_category' => null, 'badge_id' => null]);

        $this->assertFalse($this->access()->canSelfAssess($student));
        $this->assertFalse($this->access()->canView($student));
    }

    public function test_committee_seat_grants_review_not_manage(): void
    {
        $chair = $this->user();
        $member = $this->employee();
        $this->seat($chair, $member);

        $this->assertTrue($this->access()->canReview($member));
        $this->assertFalse($this->access()->canManage($member));
    }

    public function test_hr_permissions_grant_manage_and_review(): void
    {
        $hr = $this->withPermissions($this->user(), ['iheat.manage']);
        $this->assertTrue($this->access()->canManage($hr));
        $this->assertTrue($this->access()->canView($hr));

        $reviewer = $this->withPermissions($this->user(), ['iheat.review']);
        $this->assertTrue($this->access()->canReview($reviewer));
        $this->assertFalse($this->access()->canManage($reviewer));
    }

    public function test_middleware_gates_by_ability(): void
    {
        Route::middleware(['web', 'auth', 'iheat.access:review'])->get('/_iheat_probe/review', fn () => 'ok');
        Route::middleware(['web', 'auth', 'iheat.access:self'])->get('/_iheat_probe/self', fn () => 'ok');
        Route::middleware(['web', 'auth', 'iheat.access:manage'])->get('/_iheat_probe/manage', fn () => 'ok');

        $employee = $this->employee();
        $this->actingAs($employee)->get('/_iheat_probe/self')->assertOk();
        $this->actingAs($employee)->get('/_iheat_probe/review')->assertForbidden();
        $this->actingAs($employee)->get('/_iheat_probe/manage')->assertForbidden();

        $hr = $this->withPermissions($this->user(), ['iheat.manage']);
        $this->actingAs($hr)->get('/_iheat_probe/manage')->assertOk();
    }
}

<?php

namespace Tests\Feature\Rbac;

use App\Models\AccessDelegation;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DelegationHubTest extends TestCase
{
    use RefreshDatabase;

    private function emp(array $attrs = []): User
    {
        return User::factory()->create(['account_type' => 'employee'] + $attrs);
    }

    private function admin(): User
    {
        $u = $this->emp();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    /** A non-admin who can open the hub (holds roles.assign). */
    private function hubOperator(): User
    {
        $u = $this->emp();
        $role = Role::firstOrCreate(['name' => 'Access Operator']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'roles.assign'], ['module' => 'RBAC']));
        $u->roles()->attach($role);

        return $u->fresh();
    }

    public function test_hub_exposes_delegations_tab_props(): void
    {
        $this->actingAs($this->admin())->get(route('admin.access', ['tab' => 'delegations']))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('tab', 'delegations')
                ->where('canDelegate', true)
                ->has('delegationModules', 4)
                ->where('stats.delegations', 0));
    }

    public function test_admin_creates_lists_and_ends_a_delegation_over_http(): void
    {
        $admin = $this->admin();
        [$teacher, $sub] = [$this->emp(['name' => 'Tess Teacher']), $this->emp(['name' => 'Sam Sub'])];

        $res = $this->actingAs($admin)->postJson(route('admin.rbac.delegations.store'), [
            'delegator_id' => $teacher->id,
            'delegate_id'  => $sub->id,
            'modules'      => ['class_records', 'wat', 'ila', 'homeroom_attendance'],
            'reason'       => 'Maternity leave',
        ])->assertCreated();

        $id = $res->json('delegation.id');
        $this->assertSame('active', $res->json('delegation.phase'));
        $this->assertNull($res->json('delegation.ends_on'), 'no duration cap');

        $list = $this->actingAs($admin)->getJson(route('admin.rbac.delegations.index'))->assertOk();
        $this->assertSame(['Sam Sub'], collect($list->json('data'))->pluck('delegate.name')->all());

        $this->actingAs($admin)->postJson(route('admin.rbac.delegations.end', $id), ['reason' => 'Back at work'])
            ->assertOk()->assertJsonPath('delegation.phase', 'ended');

        $this->assertSame([], $this->actingAs($admin)->getJson(route('admin.rbac.delegations.index'))->json('data'));
        $this->assertCount(1, $this->actingAs($admin)->getJson(route('admin.rbac.delegations.index', ['status' => 'history']))->json('data'));
        $this->assertFalse($sub->fresh()->covers($teacher->id, 'class_records'));

        $actions = AuditLog::where('action', 'like', 'rbac.%')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['rbac.delegation_created', 'rbac.delegation_ended'], $actions);
    }

    public function test_hub_operator_without_administrator_role_cannot_create_or_end(): void
    {
        $operator = $this->hubOperator();
        [$teacher, $sub] = [$this->emp(), $this->emp()];

        $this->actingAs($operator)->getJson(route('admin.rbac.delegations.index'))->assertOk();
        $this->actingAs($operator)->postJson(route('admin.rbac.delegations.store'), [
            'delegator_id' => $teacher->id, 'delegate_id' => $sub->id, 'modules' => ['wat'],
        ])->assertForbidden();

        $d = AccessDelegation::create([
            'delegator_id' => $teacher->id, 'delegate_id' => $sub->id, 'modules' => ['wat'],
            'starts_on' => now()->toDateString(), 'status' => 'active',
        ]);
        $this->actingAs($operator)->postJson(route('admin.rbac.delegations.end', $d->id))->assertForbidden();
        $this->assertSame('active', $d->fresh()->status);
    }

    public function test_plain_user_is_locked_out_of_the_endpoints(): void
    {
        $this->actingAs($this->emp())->getJson(route('admin.rbac.delegations.index'))->assertForbidden();
    }

    public function test_validation_errors_are_reported(): void
    {
        $admin = $this->admin();
        $teacher = $this->emp();

        $this->actingAs($admin)->postJson(route('admin.rbac.delegations.store'), [
            'delegator_id' => $teacher->id, 'delegate_id' => $teacher->id, 'modules' => ['wat'],
        ])->assertStatus(422)->assertJsonValidationErrors('delegate_id');

        $this->actingAs($admin)->postJson(route('admin.rbac.delegations.store'), [
            'delegator_id' => $teacher->id, 'delegate_id' => $this->emp()->id, 'modules' => ['payroll'],
        ])->assertStatus(422)->assertJsonValidationErrors('modules.0');
    }

    public function test_simulator_lists_delegations_in_force(): void
    {
        $admin = $this->admin();
        [$teacher, $sub] = [$this->emp(['name' => 'Tess Teacher']), $this->emp()];
        app(\App\Services\Rbac\DelegationService::class)->create($admin, $teacher, $sub, ['wat']);

        $res = $this->actingAs($admin)->postJson(route('admin.rbac.simulate'), ['user_id' => $sub->id, 'permission' => 'x.y'])->assertOk();
        $this->assertSame('Tess Teacher', $res->json('delegations.covers.0.person'));
        $this->assertSame([], $res->json('delegations.covered_by'));
    }
}

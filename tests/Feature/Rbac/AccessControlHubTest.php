<?php

namespace Tests\Feature\Rbac;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessControlHubTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    private function plain(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    public function test_hub_page_renders_for_roles_assign_and_is_forbidden_otherwise(): void
    {
        $this->actingAs($this->admin())->get(route('admin.access'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/Access/Index')->where('tab', 'users')->has('stats'));

        $this->actingAs($this->plain())->get(route('admin.access'))->assertForbidden();
        $this->actingAs($this->plain())->getJson('/admin/rbac/matrix')->assertForbidden();
    }

    public function test_unknown_tab_falls_back_to_users(): void
    {
        $this->actingAs($this->admin())->get(route('admin.access', ['tab' => 'nope']))
            ->assertInertia(fn ($p) => $p->where('tab', 'users'));
    }

    public function test_legacy_rbac_pages_redirect_to_the_hub(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/roles')->assertRedirect('/admin/access?tab=roles');
        $this->actingAs($admin)->get('/admin/assign-roles')->assertRedirect('/admin/access?tab=users');
        $this->actingAs($admin)->get(route('roles.index'))->assertRedirect('/admin/access?tab=roles');
    }

    public function test_matrix_endpoint_returns_roles_permissions_and_grants(): void
    {
        $role = Role::create(['name' => 'Matrix Role']);
        $perm = Permission::create(['name' => 'matrix.test', 'module' => 'Matrix', 'description' => 'd']);
        $role->permissions()->attach($perm);

        $res = $this->actingAs($this->admin())->getJson('/admin/rbac/matrix')->assertOk();

        $this->assertContains('Matrix Role', collect($res->json('roles'))->pluck('name')->all());
        $this->assertContains($perm->id, $res->json("grants.{$role->id}"));
        $this->assertContains('facilities.create', $res->json('selfService'));
    }

    public function test_save_matrix_applies_adds_and_removes_atomically_and_audits(): void
    {
        $role = Role::create(['name' => 'Matrix Role']);
        $a = Permission::create(['name' => 'm.a', 'module' => 'M']);
        $b = Permission::create(['name' => 'm.b', 'module' => 'M']);
        $c = Permission::create(['name' => 'm.c', 'module' => 'M']);
        $role->permissions()->attach([$a->id, $b->id]);

        $this->actingAs($this->admin())->putJson('/admin/rbac/matrix', [
            'changes' => [['role_id' => $role->id, 'add' => [$c->id], 'remove' => [$a->id]]],
        ])->assertOk()->assertJsonPath('summary.0.added', 1)->assertJsonPath('summary.0.removed', 1);

        $this->assertEqualsCanonicalizing([$b->id, $c->id], $role->permissions()->pluck('permissions.id')->all());

        $log = AuditLog::where('action', 'rbac.role_permissions_changed')->latest('id')->first();
        $this->assertSame(['m.c'], $log->new_values['added']);
        $this->assertSame(['m.a'], $log->new_values['removed']);
    }

    public function test_save_matrix_refuses_to_edit_administrator_and_rolls_back_the_batch(): void
    {
        $admin = $this->admin();
        $adminRole = Role::where('name', 'Administrator')->first();
        $other = Role::create(['name' => 'Other']);
        $p = Permission::create(['name' => 'm.x', 'module' => 'M']);

        $this->actingAs($admin)->putJson('/admin/rbac/matrix', [
            'changes' => [
                ['role_id' => $other->id, 'add' => [$p->id]],
                ['role_id' => $adminRole->id, 'add' => [$p->id]],
            ],
        ])->assertStatus(422);

        $this->assertCount(0, $other->permissions()->get(), 'earlier change in the batch must roll back');
    }

    public function test_simulator_explains_grants_baseline_admin_and_denials(): void
    {
        $admin = $this->admin();
        $role = Role::create(['name' => 'Approver']);
        $perm = Permission::create(['name' => 'sim.approve', 'module' => 'Sim']);
        $role->permissions()->attach($perm);

        $holder = User::factory()->create(['account_type' => 'employee']);
        $holder->roles()->attach($role);
        $plain = $this->plain();

        $this->actingAs($admin);

        $this->postJson('/admin/rbac/simulate', ['user_id' => $holder->id, 'permission' => 'sim.approve'])
            ->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('via.0', 'Approver');

        $this->postJson('/admin/rbac/simulate', ['user_id' => $plain->id, 'permission' => 'sim.approve'])
            ->assertOk()->assertJsonPath('allowed', false)->assertJsonPath('grantable_by.0', 'Approver');

        $this->postJson('/admin/rbac/simulate', ['user_id' => $plain->id, 'permission' => 'facilities.create'])
            ->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('self_service', true);

        $this->postJson('/admin/rbac/simulate', ['user_id' => $admin->id, 'permission' => 'anything.at.all'])
            ->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('via.0', 'Administrator');
    }

    public function test_audit_feed_lists_only_rbac_events_newest_first(): void
    {
        $admin = $this->admin();
        AuditLog::create(['user_id' => $admin->id, 'action' => 'rbac.roles_changed', 'auditable_type' => User::class, 'auditable_id' => 1, 'new_values' => ['target' => 'Jane', 'added' => ['Faculty'], 'removed' => []]]);
        AuditLog::create(['user_id' => $admin->id, 'action' => 'login', 'auditable_type' => User::class, 'auditable_id' => 1]);

        $res = $this->actingAs($admin)->getJson('/admin/rbac/audit')->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame('Jane', $res->json('data.0.subject'));
    }

    public function test_deleting_a_role_that_is_still_assigned_is_refused(): void
    {
        $role = Role::create(['name' => 'Busy Role']);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($this->admin())->deleteJson("/admin/rbac/roles/{$role->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('roles', ['id' => $role->id]);

        $user->roles()->detach($role);
        $this->actingAs($this->admin())->deleteJson("/admin/rbac/roles/{$role->id}")->assertOk();
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_user_list_endpoint_filters_no_role_and_hides_app_accounts_by_default(): void
    {
        $admin = $this->admin();
        $noRole = User::factory()->create(['account_type' => 'employee', 'name' => 'Norole Person']);
        $student = User::factory()->create(['account_type' => 'student', 'name' => 'Some Student']);

        $res = $this->actingAs($admin)->getJson('/admin/rbac/users?no_role=1&per_page=100')->assertOk();
        $names = collect($res->json('data'))->pluck('name');

        $this->assertTrue($names->contains('Norole Person'));
        $this->assertFalse($names->contains('Some Student'));
    }
}

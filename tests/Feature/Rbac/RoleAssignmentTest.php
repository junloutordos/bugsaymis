<?php

namespace Tests\Feature\Rbac;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\RoleAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RoleAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function role(string $name, array $perms = []): Role
    {
        $role = Role::firstOrCreate(['name' => $name]);
        foreach ($perms as $perm) {
            $role->permissions()->syncWithoutDetaching(
                Permission::firstOrCreate(['name' => $perm], ['module' => 'Test', 'description' => $perm])
            );
        }

        return $role;
    }

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach($this->role('Administrator'));

        return $u->fresh();
    }

    public function test_sync_replaces_roles_mirrors_legacy_csv_and_writes_audit_trail(): void
    {
        $svc = app(RoleAssignmentService::class);
        $actor = $this->admin();
        $target = User::factory()->create();
        $dc = $this->role('DivisionChief');
        $staff = $this->role('Staff');
        $fad = $this->role('FAD Chief');

        $svc->sync($target, [$staff->id], $actor);
        $result = $svc->sync($target, [$dc->id, $fad->id, $staff->id], $actor, 'test');

        $this->assertEqualsCanonicalizing(['DivisionChief', 'FAD Chief'], $result['added']);
        $this->assertSame([], $result['removed']);
        $this->assertEqualsCanonicalizing([$dc->id, $fad->id, $staff->id], $target->fresh()->roles->pluck('id')->all());
        // Legacy mirror: CSV on TEXT schemas (prod/dev), primary role id on numeric ones.
        $mirror = array_map('intval', explode(',', (string) $target->fresh()->role_id));
        $this->assertNotEmpty($mirror);
        $this->assertContains($dc->id, $mirror);

        $log = AuditLog::where('action', 'rbac.roles_changed')->where('auditable_id', $target->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($actor->id, $log->user_id);
        $this->assertSame(['Staff'], $log->old_values['roles']);
        $this->assertSame('test', $log->new_values['source']);
    }

    public function test_unchanged_sync_writes_no_audit_row(): void
    {
        $svc = app(RoleAssignmentService::class);
        $target = User::factory()->create();
        $staff = $this->role('Staff');

        $svc->sync($target, [$staff->id], $this->admin());
        $before = AuditLog::where('action', 'rbac.roles_changed')->count();
        $svc->sync($target, [$staff->id], $this->admin());

        $this->assertSame($before, AuditLog::where('action', 'rbac.roles_changed')->count());
    }

    public function test_non_administrator_cannot_grant_administrator(): void
    {
        $hr = User::factory()->create();
        $hr->roles()->attach($this->role('HR'));
        $target = User::factory()->create();
        $adminRole = $this->role('Administrator');

        $this->expectException(ValidationException::class);
        app(RoleAssignmentService::class)->sync($target, [$adminRole->id], $hr);
    }

    public function test_last_active_administrator_cannot_be_removed(): void
    {
        $only = $this->admin();

        try {
            app(RoleAssignmentService::class)->sync($only, [], $only);
            $this->fail('expected the last-admin guard to trigger');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('At least one active Administrator', $e->errors()['role_ids'][0]);
        }

        $this->assertTrue($only->fresh()->roles->contains('name', 'Administrator'));
    }

    public function test_administrator_can_be_removed_when_another_active_admin_exists(): void
    {
        $a = $this->admin();
        $b = $this->admin();

        app(RoleAssignmentService::class)->sync($a, [], $b);

        $this->assertFalse($a->fresh()->roles->contains('name', 'Administrator'));
    }

    public function test_inactive_admin_does_not_count_towards_last_admin_guard(): void
    {
        $active = $this->admin();
        $inactive = $this->admin();
        $inactive->update(['status' => 'inactive']);

        $this->expectException(ValidationException::class);
        app(RoleAssignmentService::class)->sync($active, [], $active);
    }

    public function test_unknown_role_id_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(RoleAssignmentService::class)->sync(User::factory()->create(), [999999], $this->admin());
    }

    public function test_preview_reports_effective_permissions_with_granting_roles_and_warnings(): void
    {
        $a = $this->role('HR', ['hr.leave.view', 'shared.perm']);
        $b = $this->role('Payroll Officer', ['payroll.view', 'shared.perm']);

        $preview = app(RoleAssignmentService::class)->preview([$a->id, $b->id]);

        $this->assertSame(3, $preview['count']);
        $shared = collect($preview['modules'])->flatMap(fn ($m) => $m['permissions'])->firstWhere('name', 'shared.perm');
        $this->assertEqualsCanonicalizing(['HR', 'Payroll Officer'], $shared['via']);
        $this->assertNotEmpty($preview['warnings']);
    }

    public function test_user_create_applies_roles_when_actor_has_roles_assign(): void
    {
        $admin = $this->admin();
        $dc = $this->role('DivisionChief');
        $staff = $this->role('Staff');

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'New Person', 'sex' => 'Male', 'email' => 'new.person@crc.pshs.edu.ph',
            'role_ids' => [$dc->id, $staff->id],
        ])->assertRedirect();

        $created = User::where('email', 'new.person@crc.pshs.edu.ph')->firstOrFail();
        $this->assertEqualsCanonicalizing(['DivisionChief', 'Staff'], $created->roles->pluck('name')->all());
    }

    public function test_user_create_ignores_roles_without_roles_assign_permission(): void
    {
        $hr = User::factory()->create();
        $hr->roles()->attach($this->role('HR', ['users.view', 'hr.employees.manage']));
        $adminRole = $this->role('Administrator');

        $this->actingAs($hr)->post(route('users.store'), [
            'name' => 'Sneaky', 'sex' => 'Male', 'email' => 'sneaky@crc.pshs.edu.ph',
            'role_ids' => [$adminRole->id],
        ])->assertRedirect();

        $this->assertCount(0, User::where('email', 'sneaky@crc.pshs.edu.ph')->firstOrFail()->roles);
    }

    public function test_rbac_sync_endpoint_blocks_removing_last_admin_with_422(): void
    {
        $only = $this->admin();

        $this->actingAs($only)->putJson(route('admin.rbac.users.roles.sync', $only->id), ['role_ids' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role_ids');
    }
}

<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaSetting;
use App\Models\Atlas\DynaUserSetting;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaAccessAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    private function staff(string $roleName = 'Staff'): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => $roleName]));

        return $u->fresh();
    }

    public function test_non_admins_are_refused_on_every_route(): void
    {
        $staff = $this->staff();
        $target = $this->staff();
        $role = Role::firstOrCreate(['name' => 'Staff']);

        $this->actingAs($staff)->get(route('dyna-access.index'))->assertForbidden();
        $this->actingAs($staff)->post(route('dyna-access.access.set', $target), ['mode' => 'allow'])->assertForbidden();
        $this->actingAs($staff)->post(route('dyna-access.access.bulk'), ['user_ids' => [$target->id], 'mode' => 'allow'])->assertForbidden();
        $this->actingAs($staff)->patch(route('dyna-access.settings.update', $target), ['daily_cap' => 5])->assertForbidden();
        $this->actingAs($staff)->patch(route('dyna-access.global.update'), ['enabled' => false, 'default_daily_cap' => 5, 'default_voice_enabled' => false])->assertForbidden();
        $this->actingAs($staff)->post(route('dyna-access.roles.toggle', $role), ['granted' => true])->assertForbidden();
    }

    public function test_grant_creates_override_and_audit_row(): void
    {
        $admin = $this->admin();
        $target = $this->staff();

        $this->actingAs($admin)
            ->post(route('dyna-access.access.set', $target), ['mode' => 'allow', 'note' => 'trial', 'expires_at' => now()->addMonth()->toDateString()])
            ->assertRedirect();

        $this->assertDatabaseHas('dyna_access_overrides', ['user_id' => $target->id, 'mode' => 'allow', 'granted_by' => $admin->id, 'note' => 'trial']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.granted', 'auditable_id' => $target->id, 'user_id' => $admin->id]);
    }

    public function test_block_and_clear(): void
    {
        $admin = $this->admin();
        $target = $this->staff();

        $this->actingAs($admin)->post(route('dyna-access.access.set', $target), ['mode' => 'deny'])->assertRedirect();
        $this->assertDatabaseHas('dyna_access_overrides', ['user_id' => $target->id, 'mode' => 'deny']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.denied']);

        $this->actingAs($admin)->post(route('dyna-access.access.set', $target), ['mode' => 'clear'])->assertRedirect();
        $this->assertDatabaseMissing('dyna_access_overrides', ['user_id' => $target->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.cleared']);
    }

    public function test_bulk_allow_applies_to_every_selected_employee(): void
    {
        $admin = $this->admin();
        $ids = [$this->staff()->id, $this->staff()->id, $this->staff()->id];

        $this->actingAs($admin)->post(route('dyna-access.access.bulk'), ['user_ids' => $ids, 'mode' => 'allow'])->assertRedirect();

        $this->assertSame(3, DynaAccessOverride::whereIn('user_id', $ids)->where('mode', 'allow')->count());
    }

    public function test_a_student_account_cannot_be_given_access(): void
    {
        $admin = $this->admin();
        $student = User::factory()->create(['account_type' => 'student']);

        $this->actingAs($admin)->post(route('dyna-access.access.set', $student), ['mode' => 'allow'])->assertNotFound();
        $this->assertDatabaseMissing('dyna_access_overrides', ['user_id' => $student->id]);
    }

    public function test_user_settings_are_saved_and_validated(): void
    {
        $admin = $this->admin();
        $target = $this->staff();

        $this->actingAs($admin)->patch(route('dyna-access.settings.update', $target), ['daily_cap' => 7, 'voice_enabled' => true, 'confirm_mode' => 'voice'])->assertRedirect();
        $this->assertDatabaseHas('dyna_user_settings', ['user_id' => $target->id, 'daily_cap' => 7, 'voice_enabled' => 1, 'confirm_mode' => 'voice']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.settings']);

        $this->actingAs($admin)->patch(route('dyna-access.settings.update', $target), ['confirm_mode' => 'always'])->assertSessionHasErrors('confirm_mode');
    }

    public function test_global_switch_persists_and_is_audited(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->patch(route('dyna-access.global.update'), ['enabled' => false, 'default_daily_cap' => 12, 'default_voice_enabled' => true])->assertRedirect();

        $this->assertFalse(DynaSetting::get('enabled'));
        $this->assertSame(12, DynaSetting::get('default_daily_cap'));
        $this->assertTrue(DynaSetting::get('default_voice_enabled'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.switch']);
    }

    public function test_role_toggle_adds_and_removes_the_permission(): void
    {
        $admin = $this->admin();
        $role = Role::firstOrCreate(['name' => 'HR Officer']);

        $this->actingAs($admin)->post(route('dyna-access.roles.toggle', $role), ['granted' => true])->assertRedirect();
        $this->assertTrue($role->fresh()->permissions()->where('name', 'atlas.dyna.access')->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.role_granted']);

        $this->actingAs($admin)->post(route('dyna-access.roles.toggle', $role), ['granted' => false])->assertRedirect();
        $this->assertFalse($role->fresh()->permissions()->where('name', 'atlas.dyna.access')->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.access.role_revoked']);
    }

    public function test_index_lists_active_employees_with_the_reason_for_access(): void
    {
        $admin = $this->admin();
        $perm = Permission::firstOrCreate(['name' => 'atlas.dyna.access'], ['module' => 'Atlas', 'description' => 'x']);
        $chief = Role::firstOrCreate(['name' => 'Chief']);
        $chief->permissions()->syncWithoutDetaching([$perm->id]);

        $viaRole = $this->staff('Chief');
        $viaOverride = $this->staff();
        DynaAccessOverride::create(['user_id' => $viaOverride->id, 'mode' => 'allow']);
        $none = $this->staff();
        $student = User::factory()->create(['account_type' => 'student']);
        $inactive = User::factory()->create(['status' => 'inactive']);

        $response = $this->actingAs($admin)->get(route('dyna-access.index'))->assertOk();
        $employees = collect($response->viewData('page')['props']['employees'])->keyBy('id');

        $this->assertSame('role', $employees[$viaRole->id]['access']['reason']);
        $this->assertSame('allowed', $employees[$viaOverride->id]['access']['reason']);
        $this->assertSame('none', $employees[$none->id]['access']['reason']);
        $this->assertFalse($employees->has($student->id));
        $this->assertFalse($employees->has($inactive->id));
    }

    public function test_index_shows_the_division_name_of_employees_that_have_one(): void
    {
        $admin = $this->admin();
        $division = \App\Models\Division::create(['division_name' => 'Curriculum and Instruction Division', 'status' => 'active']);
        $member = $this->staff();
        $member->update(['division_id' => $division->id]);

        $response = $this->actingAs($admin)->get(route('dyna-access.index'))->assertOk();
        $employees = collect($response->viewData('page')['props']['employees'])->keyBy('id');

        $this->assertSame('Curriculum and Instruction Division', $employees[$member->id]['division']);
    }

    public function test_the_voice_session_time_limit_is_saved_and_bounded(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->patch(route('dyna-access.global.update'), ['enabled' => true, 'default_daily_cap' => 30, 'default_voice_enabled' => true, 'voice_max_session_minutes' => 10])->assertRedirect();
        $this->assertSame(10, DynaSetting::get('voice_max_session_minutes'));

        $this->actingAs($admin)->patch(route('dyna-access.global.update'), ['enabled' => true, 'default_daily_cap' => 30, 'default_voice_enabled' => true, 'voice_max_session_minutes' => 0])
            ->assertSessionHasErrors('voice_max_session_minutes');
        $this->actingAs($admin)->patch(route('dyna-access.global.update'), ['enabled' => true, 'default_daily_cap' => 30, 'default_voice_enabled' => true, 'voice_max_session_minutes' => 61])
            ->assertSessionHasErrors('voice_max_session_minutes');

        $props = $this->actingAs($admin)->get(route('dyna-access.index'))->viewData('page')['props'];
        $this->assertSame(10, $props['settings']['voice_max_session_minutes']);
    }
}

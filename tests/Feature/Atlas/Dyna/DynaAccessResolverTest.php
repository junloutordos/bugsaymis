<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaSetting;
use App\Models\Atlas\DynaUserSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaAccessResolverTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $roleNames = [], array $permissions = []): User
    {
        $user = User::factory()->create();
        foreach ($roleNames as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            foreach ($permissions as $p) {
                $perm = Permission::firstOrCreate(['name' => $p], ['module' => 'Atlas', 'description' => $p]);
                $role->permissions()->syncWithoutDetaching([$perm->id]);
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    private function access(): DynaAccess
    {
        return app(DynaAccess::class);
    }

    public function test_default_employee_has_no_access(): void
    {
        $d = $this->access()->decide($this->employee(['Staff']));
        $this->assertFalse($d->allowed);
        $this->assertSame('none', $d->reason);
    }

    public function test_role_grant_allows(): void
    {
        $d = $this->access()->decide($this->employee(['Chief'], ['atlas.dyna.access']));
        $this->assertTrue($d->allowed);
        $this->assertSame('role', $d->reason);
    }

    public function test_allow_override_allows_and_expired_allow_does_not(): void
    {
        $user = $this->employee(['Staff']);
        $override = DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow', 'expires_at' => now()->addDay()]);
        $d = $this->access()->decide($user);
        $this->assertTrue($d->allowed);
        $this->assertSame('allowed', $d->reason);

        $override->update(['expires_at' => now()->subMinute()]);
        $d = $this->access()->decide($user);
        $this->assertFalse($d->allowed);
        $this->assertSame('none', $d->reason);
    }

    public function test_deny_beats_role_grant(): void
    {
        $user = $this->employee(['Chief'], ['atlas.dyna.access']);
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'deny']);
        $d = $this->access()->decide($user);
        $this->assertFalse($d->allowed);
        $this->assertSame('denied', $d->reason);
    }

    public function test_expired_deny_no_longer_blocks_role_grant(): void
    {
        $user = $this->employee(['Chief'], ['atlas.dyna.access']);
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'deny', 'expires_at' => now()->subHour()]);
        $d = $this->access()->decide($user);
        $this->assertTrue($d->allowed);
        $this->assertSame('role', $d->reason);
    }

    public function test_administrator_is_never_blocked_by_deny(): void
    {
        $admin = $this->employee(['Administrator']);
        DynaAccessOverride::create(['user_id' => $admin->id, 'mode' => 'deny']);
        $d = $this->access()->decide($admin);
        $this->assertTrue($d->allowed);
        $this->assertSame('admin', $d->reason);
    }

    public function test_student_account_with_permission_is_denied(): void
    {
        $student = $this->employee(['Student'], ['atlas.dyna.access']);
        $d = $this->access()->decide($student);
        $this->assertFalse($d->allowed);
        $this->assertSame('not_employee', $d->reason);
    }

    public function test_inactive_employee_is_denied(): void
    {
        $user = $this->employee(['Chief'], ['atlas.dyna.access']);
        $user->update(['status' => 'inactive']);
        $d = $this->access()->decide($user->fresh());
        $this->assertFalse($d->allowed);
        $this->assertSame('not_employee', $d->reason);
    }

    public function test_kill_switch_blocks_admin_chat(): void
    {
        DynaSetting::put('enabled', false);
        $d = $this->access()->decide($this->employee(['Administrator']));
        $this->assertFalse($d->allowed);
        $this->assertSame('disabled', $d->reason);
    }

    public function test_daily_cap_null_uses_global_and_zero_blocks(): void
    {
        $user = $this->employee(['Staff']);
        $this->assertSame(30, $this->access()->dailyCap($user));

        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 0]);
        $this->assertSame(0, $this->access()->dailyCap($user->fresh()));

        DynaUserSetting::where('user_id', $user->id)->update(['daily_cap' => 12]);
        $this->assertSame(12, $this->access()->dailyCap($user->fresh()));
    }

    public function test_voice_defaults_to_global_and_user_overrides(): void
    {
        $user = $this->employee(['Staff']);
        $this->assertFalse($this->access()->voiceEnabled($user));

        DynaUserSetting::create(['user_id' => $user->id, 'voice_enabled' => true]);
        $this->assertTrue($this->access()->voiceEnabled($user->fresh()));
    }

    public function test_confirm_mode_defaults_to_tap(): void
    {
        $user = $this->employee(['Staff']);
        $this->assertSame('tap', $this->access()->confirmMode($user));

        DynaUserSetting::create(['user_id' => $user->id, 'confirm_mode' => 'voice']);
        $this->assertSame('voice', $this->access()->confirmMode($user->fresh()));
    }
}

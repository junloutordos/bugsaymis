<?php

namespace Tests\Feature\Atlas;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Atlas\WatchTowerAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WatchTowerAccessTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $perms): User
    {
        $role = Role::create(['name' => 'WT '.uniqid()]);
        foreach ($perms as $p) {
            $perm = Permission::firstOrCreate(['name' => $p], ['module' => 'Atlas']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_flag_defaults_off(): void
    {
        $this->assertFalse(WatchTowerAccess::commandCenterEnabled());
    }

    public function test_flag_on_when_setting_true(): void
    {
        SystemSetting::create(['key' => 'watchtower.command_center', 'value' => true, 'group' => 'watchtower']);
        $this->assertTrue(WatchTowerAccess::commandCenterEnabled());
    }

    public function test_cost_and_usage_require_permission(): void
    {
        $viewer = $this->userWith(['atlas.watchtower.view']);
        $this->assertFalse(WatchTowerAccess::canViewCost($viewer));
        $this->assertFalse(WatchTowerAccess::canViewUsage($viewer));

        $cost = $this->userWith(['atlas.watchtower.cost']);
        $this->assertTrue(WatchTowerAccess::canViewCost($cost));
        $this->assertFalse(WatchTowerAccess::canViewUsage($cost));
    }

    public function test_budget_null_when_unset_and_float_when_set(): void
    {
        $this->assertNull(WatchTowerAccess::budgetUsd());
        SystemSetting::create(['key' => 'watchtower.monthly_budget_usd', 'value' => 450, 'group' => 'watchtower']);
        $this->assertSame(450.0, WatchTowerAccess::budgetUsd());
    }
}

<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Reward;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HRDashboardRewardsSectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_dashboard_rewards_section_counts_praise_nominations(): void
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => 'rewards.view'], ['module' => 'Rewards', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching($perm);
        $dashboardPerm = Permission::firstOrCreate(['name' => 'hr.dashboard.view'], ['module' => 'HR', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching($dashboardPerm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => $user->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED,
        ]);
        Reward::create(['nomination_id' => $nomination->id, 'award_date' => now()->toDateString(), 'incentive_type' => 'cash', 'incentive_value' => 5000]);

        $response = $this->actingAs($user)->get(route('hr.dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('rewards.kpi.total_nominations', 1)
            ->where('rewards.kpi.awarded', 1)
            ->where('rewards.kpi.total_value', fn ($value) => (float) $value === 5000.0));
    }
}

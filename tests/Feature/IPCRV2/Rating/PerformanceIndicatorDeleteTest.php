<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceIndicatorDeleteTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private function admin(): User
    {
        $user = $this->withRole($this->person('Admin', ['email' => 'admin@crc.pshs.edu.ph']), 'Administrator');
        app(IpcrV2PermissionSeeder::class)->run();

        return $user->fresh();
    }

    private function viewer(): User
    {
        $role = Role::firstOrCreate(['name' => 'Planner']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'ipcr.view'], ['module' => 'IPCR'])->id]);
        $user = $this->person('Viewer');
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_deleting_an_indicator_removes_its_plans_and_their_rater_rules_and_is_logged(): void
    {
        $plan = $this->plan('Under it');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'campus_director']);

        $this->actingAs($this->admin())->delete(route('performanceindicator.destroy', $plan->performance_indicator_id))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('performance_indicators', ['id' => $plan->performance_indicator_id]);
        $this->assertDatabaseMissing('work_distribution_plans', ['id' => $plan->id]);
        $this->assertDatabaseMissing('ipcr_rater_rules', ['match_type' => 'work_plan', 'match_id' => $plan->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ipcr.performance_indicator.removed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ipcr.work_plan.removed']);
    }

    public function test_someone_who_can_only_view_cannot_delete_an_indicator_or_sees_the_option(): void
    {
        $plan = $this->plan('Kept');
        $this->withoutVite();
        $viewer = $this->viewer();

        $this->actingAs($viewer)->delete(route('performanceindicator.destroy', $plan->performance_indicator_id))->assertForbidden();
        $this->actingAs($viewer)->get(route('performanceindicator.index'))->assertInertia(fn ($page) => $page->where('canDelete', false));

        $this->assertDatabaseHas('work_distribution_plans', ['id' => $plan->id]);
    }

    public function test_an_indicator_with_a_plan_used_in_an_ipcr_record_is_not_deleted(): void
    {
        $unused = $this->plan('Unused');
        $used = $this->plan('Used');
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('employee_ipcrs_plan')->insert(['ipcr_id' => 1, 'plan_id' => $used->id]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->actingAs($this->admin())->delete(route('performanceindicator.destroy', $used->performance_indicator_id))->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('performance_indicators', ['id' => $used->performance_indicator_id]);
        $this->assertDatabaseHas('work_distribution_plans', ['id' => $unused->id]);
        $this->assertDatabaseHas('work_distribution_plans', ['id' => $used->id]);
    }
}

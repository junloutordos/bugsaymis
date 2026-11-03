<?php

namespace Tests\Feature\EmployeeFunctions;

use App\Models\AgencyOutcome;
use App\Models\EmployeeFunction;
use App\Models\Office;
use App\Models\Permission;
use App\Models\PerformanceIndicator;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployeeFunctionControllerTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $role = Role::create(['name' => 'HR']);
        $permission = Permission::firstOrCreate(['name' => 'employee_functions.manage'], ['module' => 'Employee Functions', 'description' => 'x']);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_index_exposes_current_year_work_distribution_plans_for_tagging(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $currentYear = (int) now()->format('Y');

        $outcome = AgencyOutcome::create(['outcome' => 'Core Functions']);
        $indicator = PerformanceIndicator::create(['agency_outcome_id' => $outcome->id, 'description' => 'x']);
        $currentPlan = WorkDistributionPlan::create([
            'performance_indicator_id' => $indicator->id,
            'success_indicator' => 'Current Year Plan',
            'fiscal_year' => $currentYear,
        ]);
        WorkDistributionPlan::create([
            'performance_indicator_id' => $indicator->id,
            'success_indicator' => 'Old Year Plan',
            'fiscal_year' => $currentYear - 5,
        ]);

        $this->actingAs($manager)->get(route('employee-functions.index', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/EmployeeFunctions')
                ->has('workDistributionPlans', 1)
                ->where('workDistributionPlans.0.id', $currentPlan->id)
            );
    }

    public function test_index_exposes_scope_options_for_bulk_assign(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create(['position' => 'Teacher III']);
        Office::create(['name' => 'GSU']);

        $this->actingAs($manager)->get(route('employee-functions.index', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/EmployeeFunctions')
                ->has('scopeOptions.roles')
                ->has('scopeOptions.offices')
                ->has('scopeOptions.divisions')
                ->has('scopeOptions.empCategories')
                ->where('scopeOptions.positions', fn ($positions) => collect($positions)->contains('Teacher III'))
                ->where('scopeOptions.allEmployees', fn ($employees) => collect($employees)->contains('id', $employee->id))
            );
    }

    private function makePlan(string $label, ?int $fiscalYear = null): WorkDistributionPlan
    {
        $outcome = AgencyOutcome::create(['outcome' => 'Core Functions ' . $label]);
        $indicator = PerformanceIndicator::create(['agency_outcome_id' => $outcome->id, 'description' => 'x']);

        return WorkDistributionPlan::create([
            'performance_indicator_id' => $indicator->id,
            'success_indicator' => $label,
            'fiscal_year' => $fiscalYear,
        ]);
    }

    public function test_store_creates_a_support_function_tagged_to_a_wdp(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $plan = $this->makePlan('x');

        $response = $this->actingAs($manager)->post(route('employee-functions.store', $employee), [
            'function_type' => 'support',
            'work_distribution_plan_ids' => [$plan->id],
            'label' => 'Member, Discipline Committee',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('employee_functions', [
            'user_id' => $employee->id,
            'function_type' => 'support',
            'source_type' => 'wdp',
            'label' => 'Member, Discipline Committee',
        ]);
        $function = EmployeeFunction::where('user_id', $employee->id)->first();
        $this->assertSame([$plan->id], $function->workDistributionPlans()->pluck('work_distribution_plans.id')->all());
    }

    public function test_store_creates_a_core_function_tagged_to_multiple_wdps(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $planA = $this->makePlan('A');
        $planB = $this->makePlan('B');

        $response = $this->actingAs($manager)->post(route('employee-functions.store', $employee), [
            'function_type' => 'core',
            'work_distribution_plan_ids' => [$planA->id, $planB->id],
            'label' => 'Multi-tagged Core Function',
            'weight_percent' => 100,
        ]);

        $response->assertRedirect();
        $function = EmployeeFunction::where('label', 'Multi-tagged Core Function')->firstOrFail();
        $this->assertSame('wdp', $function->source_type);
        $this->assertEqualsCanonicalizing(
            [$planA->id, $planB->id],
            $function->workDistributionPlans()->pluck('work_distribution_plans.id')->all()
        );
    }

    public function test_store_creates_a_manual_core_function_without_a_wdp(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();

        $response = $this->actingAs($manager)->post(route('employee-functions.store', $employee), [
            'function_type' => 'core',
            'label' => 'Teaches Grade 11 Physics',
            'weight_percent' => 100,
        ]);

        $response->assertRedirect();
        $function = EmployeeFunction::where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('manual', $function->source_type);
        $this->assertSame('Teaches Grade 11 Physics', $function->label);
        $this->assertCount(0, $function->workDistributionPlans);
    }

    public function test_store_rejects_a_fixed_core_weight_that_is_left_blank(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();

        $response = $this->actingAs($manager)->post(route('employee-functions.store', $employee), [
            'function_type' => 'core',
            'label' => 'Teaches Grade 11 Physics',
            'weight_mode' => 'locked',
        ]);

        $response->assertSessionHasErrors('weight_percent');
        $this->assertDatabaseMissing('employee_functions', ['label' => 'Teaches Grade 11 Physics']);
    }

    public function test_store_gives_a_new_support_function_the_automatic_share(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();

        $response = $this->actingAs($manager)->post(route('employee-functions.store', $employee), [
            'function_type' => 'support',
            'label' => 'Member, Discipline Committee',
        ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertDatabaseHas('employee_functions', ['label' => 'Member, Discipline Committee', 'weight_percent' => 100, 'weight_mode' => 'auto']);
    }

    public function test_update_rejects_a_fixed_weight_that_is_cleared(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'x', 'weight_percent' => 100,
        ]);

        $response = $this->actingAs($manager)->put(route('employee-functions.update', [$employee, $function]), [
            'label' => 'x',
            'weight_mode' => 'locked',
        ]);

        $response->assertSessionHasErrors('weight_percent');
        $this->assertSame('100.00', $function->fresh()->weight_percent);
    }

    public function test_update_replaces_wdp_tags_and_relabels(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $planA = $this->makePlan('A');
        $planB = $this->makePlan('B');
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'support', 'source_type' => 'manual', 'label' => 'Old label',
        ]);
        $function->workDistributionPlans()->sync([$planA->id]);

        $response = $this->actingAs($manager)->put(route('employee-functions.update', [$employee, $function]), [
            'label' => 'New label',
            'work_distribution_plan_ids' => [$planB->id],
        ]);

        $response->assertRedirect();
        $function->refresh();
        $this->assertSame('New label', $function->label);
        $this->assertSame('wdp', $function->source_type);
        $this->assertSame([$planB->id], $function->workDistributionPlans()->pluck('work_distribution_plans.id')->all());
    }

    public function test_update_keeps_a_fixed_weight_when_the_request_does_not_name_a_mode(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $fixed = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Fixed one',
            'weight_percent' => 30, 'weight_mode' => 'locked',
        ]);
        EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Other', 'weight_mode' => 'auto']);

        $this->actingAs($manager)->put(route('employee-functions.update', [$employee, $fixed]), ['label' => 'Renamed'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $fixed->refresh();
        $this->assertSame('Renamed', $fixed->label);
        $this->assertSame('locked', $fixed->weight_mode);
        $this->assertEquals(30, $fixed->weight_percent);
    }

    public function test_update_keeps_a_fixed_weight_when_the_form_sends_it_back(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $fixed = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Fixed one',
            'weight_percent' => 30, 'weight_mode' => 'locked',
        ]);
        $other = EmployeeFunction::create(['user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Other', 'weight_mode' => 'auto']);

        $this->actingAs($manager)->put(route('employee-functions.update', [$employee, $fixed]), [
            'label' => 'Renamed', 'weight_mode' => 'locked', 'weight_percent' => '30.00',
        ])->assertRedirect();

        $this->assertSame('locked', $fixed->fresh()->weight_mode);
        $this->assertEquals(30, $fixed->fresh()->weight_percent);
        $this->assertEquals(70, $other->fresh()->weight_percent);
    }

    public function test_choosing_automatic_split_on_purpose_still_releases_a_fixed_weight(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $fixed = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'Fixed one',
            'weight_percent' => 30, 'weight_mode' => 'locked',
        ]);

        $this->actingAs($manager)->put(route('employee-functions.update', [$employee, $fixed]), ['label' => 'Fixed one', 'weight_mode' => 'auto'])
            ->assertRedirect();

        $this->assertSame('auto', $fixed->fresh()->weight_mode);
    }

    public function test_update_can_clear_wdp_tags_back_to_manual(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $plan = $this->makePlan('x');
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'support', 'source_type' => 'wdp', 'label' => 'x',
        ]);
        $function->workDistributionPlans()->sync([$plan->id]);

        $this->actingAs($manager)->put(route('employee-functions.update', [$employee, $function]), [
            'label' => 'x',
        ])->assertRedirect();

        $function->refresh();
        $this->assertSame('manual', $function->source_type);
        $this->assertCount(0, $function->workDistributionPlans);
    }

    public function test_destroy_removes_a_function_row(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'x',
        ]);

        $response = $this->actingAs($manager)->delete(route('employee-functions.destroy', [$employee, $function]));

        $response->assertRedirect();
        $this->assertDatabaseMissing('employee_functions', ['id' => $function->id]);
    }

    public function test_destroy_records_a_dismissal_for_an_auto_synced_function(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'support', 'source_type' => EmployeeFunction::SOURCE_LOAD_ASSIGNMENT,
            'sync_source_key' => 'committee_assignment:99', 'label' => 'Some Committee',
        ]);

        $this->actingAs($manager)->delete(route('employee-functions.destroy', [$employee, $function]))->assertRedirect();

        $this->assertDatabaseHas('employee_function_sync_dismissals', [
            'user_id' => $employee->id, 'sync_source_key' => 'committee_assignment:99',
        ]);
        $this->assertDatabaseMissing('employee_functions', ['id' => $function->id]);
    }

    public function test_destroy_does_not_record_a_dismissal_for_a_manual_function(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'x',
        ]);

        $this->actingAs($manager)->delete(route('employee-functions.destroy', [$employee, $function]))->assertRedirect();

        $this->assertDatabaseCount('employee_function_sync_dismissals', 0);
    }

    public function test_destroy_prunes_its_unrated_materialized_ipcr_v2_item(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'IT Management', 'weight_percent' => 100,
        ]);
        $period = \App\Models\IPCRRatingPeriod::create(['label' => 'FY2026-1', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $record = (new \App\Services\IPCRV2\IpcrV2GenerationService())->generateTargets($employee, $period);
        $itemId = $record->coreItems->first()->id;

        $this->actingAs($manager)->delete(route('employee-functions.destroy', [$employee, $function]))->assertRedirect();

        $this->assertDatabaseMissing('ipcr_v2_core_items', ['id' => $itemId]);
    }

    public function test_destroy_preserves_a_materialized_item_that_already_has_an_accomplishment(): void
    {
        $manager = $this->manager();
        $employee = User::factory()->create();
        $function = EmployeeFunction::create([
            'user_id' => $employee->id, 'function_type' => 'core', 'source_type' => 'manual', 'label' => 'IT Management', 'weight_percent' => 100,
        ]);
        $period = \App\Models\IPCRRatingPeriod::create(['label' => 'FY2026-1', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true]);
        $record = (new \App\Services\IPCRV2\IpcrV2GenerationService())->generateTargets($employee, $period);
        $item = $record->coreItems->first();
        $item->update(['actual_accomplishment' => 'Implemented the new network.']);

        $this->actingAs($manager)->delete(route('employee-functions.destroy', [$employee, $function]))->assertRedirect();

        $this->assertDatabaseHas('ipcr_v2_core_items', ['id' => $item->id, 'actual_accomplishment' => 'Implemented the new network.']);
        $this->assertDatabaseMissing('employee_functions', ['id' => $function->id]);
    }

    public function test_non_manager_cannot_access(): void
    {
        $employee = User::factory()->create();
        $someUser = User::factory()->create();

        $this->actingAs($someUser)->get(route('employee-functions.index', $employee))->assertForbidden();
    }
}

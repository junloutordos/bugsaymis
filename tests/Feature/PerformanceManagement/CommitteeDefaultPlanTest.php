<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\AgencyOutcome;
use App\Models\Committee;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\PerformanceIndicator;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A new committee starts with the default Work Distribution Plan (system setting committee.default_plan_id). */
class CommitteeDefaultPlanTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $admin;
    }

    private function plan(string $text): WorkDistributionPlan
    {
        $outcome = AgencyOutcome::create(['outcome' => 'x']);
        $indicator = PerformanceIndicator::create(['agency_outcome_id' => $outcome->id, 'description' => 'x']);

        return WorkDistributionPlan::create(['performance_indicator_id' => $indicator->id, 'success_indicator' => $text]);
    }

    private function useDefault(WorkDistributionPlan $plan): void
    {
        SystemSetting::updateOrCreate(['key' => 'committee.default_plan_id'], ['value' => $plan->id, 'group' => 'committees']);
    }

    private function term(): void
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31']);
        AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Full Term', 'term_type' => 'full_term', 'is_current' => true]);
    }

    public function test_a_new_committee_gets_the_default_plan_when_the_form_sent_no_plan_list(): void
    {
        $this->term();
        $default = $this->plan('100% reports, resolutions, policies prepared without error');
        $this->useDefault($default);

        $this->actingAs($this->admin())->post(route('pm-committees.catalog.store'), ['name' => 'Hazard Allowance Committee'])->assertRedirect();

        $committee = Committee::where('name', 'Hazard Allowance Committee')->firstOrFail();
        $this->assertSame([$default->id], $committee->workDistributionPlans()->pluck('work_distribution_plans.id')->all());
    }

    public function test_an_explicit_choice_is_not_overridden(): void
    {
        $this->term();
        $this->useDefault($this->plan('Default'));
        $chosen = $this->plan('Chosen');

        $this->actingAs($this->admin())->postJson(route('pm-committees.catalog.store'), ['name' => 'Chosen Committee', 'plan_ids' => [$chosen->id]])->assertRedirect();

        $this->assertSame([$chosen->id], Committee::where('name', 'Chosen Committee')->firstOrFail()->workDistributionPlans()->pluck('work_distribution_plans.id')->all());
    }

    public function test_unticking_everything_on_purpose_leaves_it_empty(): void
    {
        $this->term();
        $this->useDefault($this->plan('Default'));

        $this->actingAs($this->admin())->postJson(route('pm-committees.catalog.store'), ['name' => 'Bare Committee', 'plan_ids' => []])->assertRedirect();

        $this->assertSame(0, Committee::where('name', 'Bare Committee')->firstOrFail()->workDistributionPlans()->count());
    }

    public function test_nothing_is_tagged_when_no_default_is_set_or_the_plan_is_gone(): void
    {
        $this->term();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('pm-committees.catalog.store'), ['name' => 'No Default'])->assertRedirect();
        $this->assertSame(0, Committee::where('name', 'No Default')->firstOrFail()->workDistributionPlans()->count());

        SystemSetting::create(['key' => 'committee.default_plan_id', 'value' => 999999, 'group' => 'committees']);
        $this->actingAs($admin)->post(route('pm-committees.catalog.store'), ['name' => 'Gone Plan'])->assertRedirect();
        $this->assertSame(0, Committee::where('name', 'Gone Plan')->firstOrFail()->workDistributionPlans()->count());
    }

    public function test_the_committee_page_offers_the_default_plan_id(): void
    {
        $this->term();
        $default = $this->plan('Default');
        $this->useDefault($default);

        $this->actingAs($this->admin())->get(route('pm-committees.index'))->assertInertia(fn ($page) => $page->where('defaultPlanId', $default->id));
    }
}

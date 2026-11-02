<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\Committee;
use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\FunctionWeightBalancer;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunctionWeightBalancingTest extends TestCase
{
    use RefreshDatabase;

    private function term(): AcademicTerm
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31']);

        return AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Full Term', 'term_type' => 'full_term', 'is_current' => true]);
    }

    private function seat(User $u, AcademicTerm $term, string $name): FacultyCommitteeAssignment
    {
        $committee = Committee::create(['name' => $name]);

        return FacultyCommitteeAssignment::create([
            'user_id' => $u->id, 'school_year_id' => $term->school_year_id, 'academic_term_id' => $term->id,
            'committee_id' => $committee->id, 'committee_name' => $name, 'role' => 'member', 'status' => 'active',
        ]);
    }

    private function support(User $u)
    {
        return EmployeeFunction::where('user_id', $u->id)->support()->orderBy('id')->get();
    }

    public function test_committee_sync_splits_support_equally_to_100(): void
    {
        $term = $this->term();
        $u = User::factory()->create();
        foreach (['Grievance', 'Awards', 'Safety'] as $n) {
            $this->seat($u, $term, $n);
        }

        (new CommitteeIpcrSyncService())->syncForUser($u);

        $rows = $this->support($u);
        $this->assertCount(3, $rows);
        $this->assertEquals(100.0, round($rows->sum('weight_percent'), 2));
        $this->assertSame(['auto', 'auto', 'auto'], $rows->pluck('weight_mode')->all());
    }

    public function test_locked_weight_survives_resync_and_others_share_the_rest(): void
    {
        $term = $this->term();
        $u = User::factory()->create();
        foreach (['Grievance', 'Awards', 'Safety'] as $n) {
            $this->seat($u, $term, $n);
        }
        (new CommitteeIpcrSyncService())->syncForUser($u);

        $first = $this->support($u)->first();
        $first->update(['weight_mode' => 'locked', 'weight_percent' => 40]);
        FunctionWeightBalancer::rebalance($u->id);

        (new CommitteeIpcrSyncService())->syncForUser($u);

        $rows = $this->support($u);
        $this->assertEquals(40.0, (float) $rows->first()->fresh()->weight_percent);
        $this->assertSame('locked', $rows->first()->fresh()->weight_mode);
        $this->assertEquals(30.0, (float) $rows[1]->fresh()->weight_percent);
        $this->assertEquals(100.0, round($this->support($u)->sum('weight_percent'), 2));
    }

    public function test_deleting_a_function_reshares_its_weight(): void
    {
        $term = $this->term();
        $u = User::factory()->create();
        foreach (['A', 'B'] as $n) {
            $this->seat($u, $term, $n);
        }
        (new CommitteeIpcrSyncService())->syncForUser($u);

        $this->support($u)->first()->delete();

        $rows = $this->support($u);
        $this->assertCount(1, $rows);
        $this->assertEquals(100.0, (float) $rows->first()->weight_percent);
    }

    public function test_manual_core_and_support_pools_are_independent_and_each_100(): void
    {
        $this->term();
        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator'])->id);
        $u = User::factory()->create();
        $this->actingAs($admin);

        foreach (['One', 'Two'] as $l) {
            $this->post(route('employee-functions.store', $u->id), ['function_type' => 'core', 'label' => $l, 'weight_mode' => 'auto'])->assertSessionHasNoErrors();
        }
        $this->post(route('employee-functions.store', $u->id), ['function_type' => 'support', 'label' => 'S', 'weight_mode' => 'auto'])->assertSessionHasNoErrors();

        $this->assertEquals(100.0, round(FunctionWeightBalancer::poolRows($u->id, 'core')->sum('weight_percent'), 2));
        $this->assertEquals(100.0, round(FunctionWeightBalancer::poolRows($u->id, 'support')->sum('weight_percent'), 2));
        $this->assertEquals([50.0, 50.0], FunctionWeightBalancer::poolRows($u->id, 'core')->map(fn ($r) => (float) $r->weight_percent)->all());
    }

    public function test_locked_weights_over_100_are_rejected_with_the_room_left(): void
    {
        $this->term();
        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator'])->id);
        $u = User::factory()->create();
        $this->actingAs($admin);

        $this->post(route('employee-functions.store', $u->id), ['function_type' => 'support', 'label' => 'A', 'weight_mode' => 'locked', 'weight_percent' => 70])->assertSessionHasNoErrors();
        $this->post(route('employee-functions.store', $u->id), ['function_type' => 'support', 'label' => 'B', 'weight_mode' => 'locked', 'weight_percent' => 40])
            ->assertSessionHasErrors('weight_percent');
        $this->assertSame(1, $this->support($u)->count());
    }

    public function test_preview_matches_what_saving_produces(): void
    {
        $this->term();
        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator'])->id);
        $u = User::factory()->create();
        $this->actingAs($admin);
        $this->post(route('employee-functions.store', $u->id), ['function_type' => 'support', 'label' => 'A', 'weight_mode' => 'auto']);

        $res = $this->postJson(route('employee-functions.weight-preview', $u->id), ['function_type' => 'support', 'weight_mode' => 'auto', 'label' => 'B'])->assertOk();
        $this->assertEquals([50.0, 50.0], collect($res['rows'])->pluck('after')->all());
        $this->assertEquals(100.0, $res['total']);
    }
}

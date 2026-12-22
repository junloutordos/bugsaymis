<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\EmployeeFunction;
use App\Services\IPCRV2\Rating\RowSourceBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RowSourceBuilderTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private function rows($user): array
    {
        return app(RowSourceBuilder::class)->forPerson($user, $this->term())
            ->map(fn ($row) => "{$row->kind}: {$row->label}")->all();
    }

    public function test_it_lists_teaching_designation_committee_and_personnel_rows(): void
    {
        $user = $this->person('Teacher');
        $this->teaches($user, 'Physics 1');
        $this->holds($user, $this->designation('ALP-DEBATE', 'ALA Advisory'));
        $this->load($user, ['assignment_type' => 'research', 'load_units' => 1]);
        $this->seat($user, $this->committee('Grievance'), 'chairperson');
        $this->seat($user, $this->committee('Sports'), 'member');
        $plan = $this->plan('Keep the lab inventory current');
        DB::table('plan_user')->insert(['work_distribution_plan_id' => $plan->id, 'user_id' => $user->id]);

        $this->assertSame([
            'teaching: Physics 1',
            'designation: ALP-DEBATE',
            'research: Research Load',
            'committee_chair: Grievance',
            'committee_member: Sports',
            'personnel_plan: Keep the lab inventory current',
        ], $this->rows($user));
    }

    public function test_two_subjects_make_one_teaching_row_each_and_a_committee_seat_is_counted_once(): void
    {
        $user = $this->person('Teacher');
        $this->teaches($user, 'Physics 1');
        $this->teaches($user, 'Physics 1');
        $this->teaches($user, 'Physics 2');
        $mirror = $this->load($user, ['assignment_type' => 'committee', 'load_units' => 1]);
        $this->seat($user, $this->committee('Sports'), 'member', ['load_assignment_id' => $mirror->id]);

        $this->assertSame(['teaching: Physics 1', 'teaching: Physics 2', 'committee_member: Sports'], $this->rows($user));
    }

    public function test_a_designation_with_two_plans_gives_two_sources(): void
    {
        $user = $this->person('Adviser');
        $designation = $this->designation('ALP-DEBATE', 'ALA Advisory');
        $plans = [$this->plan('Run sessions'), $this->plan('File the report')];
        $designation->workDistributionPlans()->sync(array_map(fn ($p) => $p->id, $plans));
        $this->holds($user, $designation);

        $sources = app(RowSourceBuilder::class)->forPerson($user, $this->term());

        $this->assertSame([$plans[0]->id, $plans[1]->id], $sources->pluck('planId')->all());
        $this->assertSame([$designation->id, $designation->id], $sources->pluck('designationId')->all());
    }

    public function test_it_writes_nothing(): void
    {
        $user = $this->person('Teacher');
        $this->teaches($user, 'Physics 1');
        $plansBefore = DB::table('work_distribution_plans')->count();

        $this->rows($user);

        $this->assertSame(0, EmployeeFunction::count());
        $this->assertSame($plansBefore, DB::table('work_distribution_plans')->count());
    }
}

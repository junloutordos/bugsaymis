<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\User;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use App\Services\IPCRV2\Rating\RaterResolution;
use App\Services\IPCRV2\Rating\RaterResolver;
use App\Services\IPCRV2\Rating\RowSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RaterResolverTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $who = [];

    /** @var array<string, \App\Models\FacultyLoading\Designation> */
    private array $pos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->term();

        foreach (['ALP-DEBATE' => 'ALA Advisory', 'COORD-ALP' => 'Coordinatorship', 'COORD-DRRM' => 'Coordinatorship', 'COORD-EXTERNAL' => 'Coordinatorship', 'SCO-789' => 'Student Conduct Officer', 'AUH-PHY' => 'Academic Unit Head', 'ACIDAA' => 'Supervisory', 'ACIDSA' => 'Supervisory', 'CID-Chief' => 'Supervisory', 'PDC-CHAIR' => 'Special Assignment', 'COORD-NEW' => 'Coordinatorship'] as $code => $category) {
            $this->pos[$code] = $this->designation($code, $category);
        }

        foreach (['director', 'cidChief', 'acidaa', 'acidsa', 'unitHead', 'teacher', 'alpCoordinator', 'adviser', 'chair', 'parentChair', 'member'] as $name) {
            $this->who[$name] = $this->person($name);
        }
        $this->withRole($this->who['director'], 'OCD');
        $this->withRole($this->who['cidChief'], 'CID Chief');
        $this->divisionChief($this->who['cidChief']);

        $unit = AcademicUnit::create(['code' => 'PHY', 'name' => 'Physics', 'head_user_id' => $this->who['unitHead']->id, 'school_year_id' => $this->term()->school_year_id, 'is_active' => true]);
        foreach (['teacher', 'unitHead'] as $name) {
            $this->who[$name]->forceFill(['academic_unit_id' => $unit->id])->save();
        }

        $this->holds($this->who['unitHead'], $this->pos['AUH-PHY']);
        $this->holds($this->who['acidaa'], $this->pos['ACIDAA']);
        $this->holds($this->who['acidsa'], $this->pos['ACIDSA']);
        $this->holds($this->who['cidChief'], $this->pos['CID-Chief']);
        $this->holds($this->who['alpCoordinator'], $this->pos['COORD-ALP']);

        app(DefaultRatingChain::class)->apply();
    }

    private function resolve(string $ratee, RowSource $source): RaterResolution
    {
        return app(RaterResolver::class)->resolve($this->who[$ratee]->fresh(), $source, $this->term());
    }

    private function position(string $code, ?int $planId = null): RowSource
    {
        return new RowSource(RowSource::DESIGNATION, $code, designationId: $this->pos[$code]->id, planId: $planId);
    }

    private function teaching(): RowSource
    {
        return new RowSource(RowSource::TEACHING, 'Physics');
    }

    public static function chain(): array
    {
        return [
            'faculty teaching' => ['teacher', 'teaching', 'unitHead'],
            'unit head teaching' => ['unitHead', 'teaching', 'acidaa'],
            'unit headship' => ['unitHead', 'AUH-PHY', 'acidaa'],
            'ALP adviser' => ['adviser', 'ALP-DEBATE', 'alpCoordinator'],
            'ALP coordinator' => ['alpCoordinator', 'COORD-ALP', 'acidsa'],
            'ACIDSA teaching' => ['acidsa', 'teaching', 'cidChief'],
            'ACIDAA position' => ['acidaa', 'ACIDAA', 'cidChief'],
            'CID chief teaching' => ['cidChief', 'teaching', 'director'],
            'conduct officer' => ['member', 'SCO-789', 'director'],
            'DRRM' => ['member', 'COORD-DRRM', 'director'],
            'external affairs' => ['member', 'COORD-EXTERNAL', 'director'],
            'special assignment' => ['member', 'PDC-CHAIR', 'director'],
        ];
    }

    #[DataProvider('chain')]
    public function test_each_line_of_the_approved_chain(string $ratee, string $row, string $expected): void
    {
        $result = $this->resolve($ratee, $row === 'teaching' ? $this->teaching() : $this->position($row));

        $this->assertSame($expected, $result->rater?->name, $result->reason);
    }

    public function test_committee_rows_follow_the_seats(): void
    {
        $parent = $this->committee('Main');
        $sub = $this->committee('Sub', ['parent_committee_id' => $parent->id]);
        $this->seat($this->who['parentChair'], $parent, 'chairperson');
        $this->seat($this->who['chair'], $sub, 'chairperson');

        $member = new RowSource(RowSource::COMMITTEE_MEMBER, 'Sub', committeeId: $sub->id);
        $chair = fn ($committee) => new RowSource(RowSource::COMMITTEE_CHAIR, $committee->name, committeeId: $committee->id);

        $this->assertSame('chair', $this->resolve('member', $member)->rater?->name);
        $this->assertSame('director', $this->resolve('parentChair', $chair($parent))->rater?->name);
        $this->assertSame('parentChair', $this->resolve('chair', $chair($sub))->rater?->name);
    }

    public function test_a_position_without_a_rule_goes_to_the_primary_supervisor(): void
    {
        $result = $this->resolve('teacher', $this->position('COORD-NEW'));

        $this->assertSame('unitHead', $result->rater?->name);
        $this->assertContains('no_rule', $result->flags);
    }

    public function test_a_work_plan_rule_beats_the_designation_rule(): void
    {
        $plan = $this->plan('Run sessions');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'user', 'rater_ref' => (string) $this->who['chair']->id]);

        $this->assertSame('chair', $this->resolve('adviser', $this->position('ALP-DEBATE', $plan->id))->rater?->name);
    }

    public function test_a_vacant_coordinator_passes_up_to_the_assistant_chief(): void
    {
        \App\Models\FacultyLoading\LoadAssignment::where('designation_id', $this->pos['COORD-ALP']->id)->delete();

        $result = $this->resolve('adviser', $this->position('ALP-DEBATE'));

        $this->assertSame('acidsa', $result->rater?->name);
        $this->assertContains('vacant_escalated', $result->flags);
        $this->assertStringContainsString('vacant', $result->reason);
    }

    public function test_nobody_resolves_to_themselves(): void
    {
        $result = $this->resolve('alpCoordinator', $this->position('ALP-DEBATE'));

        $this->assertSame('acidsa', $result->rater?->name);
        $this->assertContains('self_escalated', $result->flags);
    }

    public function test_two_holders_are_flagged_and_the_latest_is_picked(): void
    {
        $this->holds($this->who['member'], $this->pos['COORD-ALP']);

        $result = $this->resolve('adviser', $this->position('ALP-DEBATE'));

        $this->assertSame('member', $result->rater?->name);
        $this->assertContains('two_holders', $result->flags);
    }

    public function test_rules_that_point_at_each_other_end_at_the_director(): void
    {
        $a = $this->designation('A', 'Loop');
        $b = $this->designation('B', 'Loop');
        foreach ([[$a, $b], [$b, $a]] as [$from, $to]) {
            IpcrRaterRule::create(['match_type' => 'designation', 'match_id' => $from->id, 'rater_type' => 'designation', 'rater_ref' => (string) $to->id]);
        }

        $result = $this->resolve('member', new RowSource(RowSource::DESIGNATION, 'A', designationId: $a->id));

        $this->assertSame('director', $result->rater?->name);
    }

    public function test_no_campus_director_means_no_rater_without_an_error(): void
    {
        $this->who['director']->roles()->detach();

        $result = $this->resolve('member', $this->position('SCO-789'));

        $this->assertNull($result->rater);
        $this->assertContains('no_rater', $result->flags);
    }

    public function test_one_person_with_three_hats_gets_a_rater_per_row(): void
    {
        $committee = $this->committee('Sports');
        $this->seat($this->who['unitHead'], $committee, 'chairperson');

        $this->assertSame('acidaa', $this->resolve('unitHead', $this->teaching())->rater?->name);
        $this->assertSame('alpCoordinator', $this->resolve('unitHead', $this->position('ALP-DEBATE'))->rater?->name);
        $this->assertSame('director', $this->resolve('unitHead', new RowSource(RowSource::COMMITTEE_CHAIR, 'Sports', committeeId: $committee->id))->rater?->name);
    }
}

<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\AgencyOutcome;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use App\Services\IPCRV2\Rating\RaterResolver;
use App\Services\IPCRV2\Rating\RatingChainOverview;
use App\Services\IPCRV2\Rating\RowSource;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RatingChainReviewFixesTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->term();
        $this->director = $this->withRole($this->person('Director'), 'OCD');
    }

    private function admin(): User
    {
        $user = $this->withRole($this->person('Admin', ['email' => 'admin@crc.pshs.edu.ph']), 'Administrator');
        app(IpcrV2PermissionSeeder::class)->run();

        return $user->fresh();
    }

    private function raterName(User $ratee, RowSource $source): ?string
    {
        return app(RaterResolver::class)->resolve($ratee->fresh(), $source, $this->term())->rater?->name;
    }

    public function test_a_work_plan_rule_does_not_move_a_chiefs_teaching_to_the_unit_head(): void
    {
        $chief = $this->person('Chief');
        $this->divisionChief($chief);
        $head = $this->person('Head');
        $unit = AcademicUnit::create(['code' => 'PHY', 'name' => 'Physics', 'head_user_id' => $head->id, 'school_year_id' => $this->term()->school_year_id, 'is_active' => true]);
        $chief->forceFill(['academic_unit_id' => $unit->id])->save();
        $plan = $this->plan('Teach', ['load_source' => 'teaching']);
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'academic_unit_head']);
        $row = new RowSource(RowSource::TEACHING, 'Physics', planId: $plan->id);

        $this->assertSame('Director', $this->raterName($chief, $row));

        // A named person is a deliberate choice and still wins.
        IpcrRaterRule::where('match_id', $plan->id)->update(['rater_type' => 'user', 'rater_ref' => (string) $head->id]);
        $this->assertSame('Head', $this->raterName($chief, $row));
    }

    public function test_a_sub_committee_chair_or_member_tries_the_parent_chair_before_the_director(): void
    {
        $parent = $this->committee('Main');
        $sub = $this->committee('Sub', ['parent_committee_id' => $parent->id]);
        $parentChair = $this->person('ParentChair');
        $this->seat($parentChair, $parent, 'chairperson');
        $plan = $this->plan('Committee work');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'committee_chair']);

        // Member of a sub-committee with no chair of its own.
        $member = $this->person('Member');
        $this->assertSame('ParentChair', $this->raterName($member, new RowSource(RowSource::COMMITTEE_MEMBER, 'Sub', committeeId: $sub->id)));

        // Sub-committee chair, on a plan that says "the committee's chair".
        $subChair = $this->person('SubChair');
        $this->seat($subChair, $sub, 'chairperson');
        $this->assertSame('ParentChair', $this->raterName($subChair, new RowSource(RowSource::COMMITTEE_CHAIR, 'Sub', committeeId: $sub->id, planId: $plan->id)));
    }

    public function test_a_designation_rule_beats_a_category_rule_for_teaching_whatever_the_order(): void
    {
        $unitHead = $this->designation('AUH-PHY', 'Academic Unit Head');
        $assistant = $this->designation('ACIDSA', 'Supervisory');
        $academic = $this->designation('ACIDAA', 'Supervisory');
        app(DefaultRatingChain::class)->apply();
        $chief = $this->withRole($this->person('CidChief'), 'CID Chief');
        $this->holds($this->person('Acidaa'), $academic);
        $person = $this->person('TwoHats');
        $this->holds($person, $unitHead);   // assigned first
        $this->holds($person, $assistant);

        $this->assertSame($chief->name, $this->raterName($person, new RowSource(RowSource::TEACHING, 'Physics')));
    }

    public function test_two_campus_directors_are_flagged(): void
    {
        $this->withRole($this->person('SecondDirector'), 'OCD');
        app(DefaultRatingChain::class)->apply();

        $health = app(RatingChainOverview::class)->health($this->term());
        $result = app(RaterResolver::class)->resolve($this->person('Member'), new RowSource(RowSource::COMMITTEE_CHAIR, 'x'), $this->term());

        $this->assertSame(['Campus Director (Director, SecondDirector)'], $health['two_holders']);
        $this->assertContains('two_holders', $result->flags);
    }

    public function test_old_text_mapping_leaves_plans_the_chain_already_covers(): void
    {
        $teaching = $this->plan('Teach', ['load_source' => 'teaching', 'rated_by' => 'Immediate Head']);
        $designated = $this->plan('Advise', ['rated_by' => 'Immediate Head']);
        $this->designation('ALP-DEBATE', 'ALA Advisory')->workDistributionPlans()->sync([$designated->id]);
        $loose = $this->plan('Clerical', ['rated_by' => 'Immediate Head']);

        $this->assertSame(1, app(RatingChainOverview::class)->health($this->term())['unmapped_plans']);

        $this->actingAs($this->admin())->post(route('ipcr-v2.rating-chain.map-legacy'), ['rated_by' => 'Immediate Head', 'rater_type' => 'supervisor'])->assertSessionHasNoErrors();

        $this->assertSame([$loose->id], IpcrRaterRule::where('match_type', 'work_plan')->pluck('match_id')->all());
        $this->assertNull(IpcrRaterRule::where('match_type', 'work_plan')->whereIn('match_id', [$teaching->id, $designated->id])->first());
    }

    public function test_spellings_that_differ_only_in_case_or_spaces_are_one_group(): void
    {
        $this->plan('A', ['rated_by' => 'Immediate Head']);
        $this->plan('B', ['rated_by' => 'Immediate head ']);
        $this->withoutVite();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('ipcr-v2.rating-chain.index'))
            ->assertInertia(fn ($page) => $page->component('IPCRV2/RatingChain/Index', false)
                ->has('legacyRaters', 1)->where('legacyRaters.0.unmapped', 2));

        $this->post(route('ipcr-v2.rating-chain.map-legacy'), ['rated_by' => 'Immediate Head', 'rater_type' => 'supervisor']);

        $this->assertSame(2, IpcrRaterRule::where('match_type', 'work_plan')->count());
    }

    public function test_copying_the_framework_keeps_the_work_plan_rater(): void
    {
        $plan = $this->plan('Keep me', ['fiscal_year' => 2026]);
        AgencyOutcome::query()->update(['fiscal_year' => 2026]);
        \App\Models\PerformanceIndicator::query()->update(['fiscal_year' => 2026]);
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $plan->id, 'rater_type' => 'campus_director']);

        $this->actingAs($this->admin())->post(route('ipcr-rating-periods.copyFramework'), ['source_year' => 2026, 'target_year' => 2027])->assertSessionHasNoErrors();

        $clone = WorkDistributionPlan::where('fiscal_year', 2027)->firstOrFail();
        $this->assertSame('campus_director', IpcrRaterRule::where('match_type', 'work_plan')->where('match_id', $clone->id)->value('rater_type'));
    }
}

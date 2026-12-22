<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrRaterRule;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use App\Services\IPCRV2\Rating\RatingChainOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RatingChainOverviewTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private array $pos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->term();
        foreach (['ALP-DEBATE' => 'ALA Advisory', 'COORD-ALP' => 'Coordinatorship', 'ACIDSA' => 'Supervisory', 'ACIDAA' => 'Supervisory', 'AUH-PHY' => 'Academic Unit Head'] as $code => $category) {
            $this->pos[$code] = $this->designation($code, $category);
        }
        $this->withRole($this->person('Director'), 'OCD');
        $this->withRole($this->person('Chief'), 'CID Chief');
        app(DefaultRatingChain::class)->apply();
    }

    private function nodes(): \Illuminate\Support\Collection
    {
        return collect(app(RatingChainOverview::class)->nodes($this->term()))->keyBy('key');
    }

    public function test_nodes_form_one_tree_under_the_campus_director(): void
    {
        $nodes = $this->nodes();
        $coordinator = 'designation:' . $this->pos['COORD-ALP']->id;
        $assistant = 'designation:' . $this->pos['ACIDSA']->id;

        $this->assertNull($nodes['campus_director']['parent_key']);
        $this->assertSame($assistant, $nodes[$coordinator]['parent_key']);
        $this->assertSame('role:CID Chief', $nodes[$assistant]['parent_key']);
        $this->assertSame('campus_director', $nodes['role:CID Chief']['parent_key']);
        $this->assertContains('ALA Advisory', $nodes[$coordinator]['rates']);
        $this->assertContains('Committee members', $nodes['committee_chair']['rates']);

        foreach ($nodes as $node) {
            for ($seen = [], $at = $node; $at['parent_key']; $at = $nodes[$at['parent_key']]) {
                $this->assertArrayNotHasKey($at['key'], $seen, 'cycle');
                $seen[$at['key']] = true;
            }
        }
    }

    public function test_rules_that_point_at_each_other_are_reported_and_still_form_a_tree(): void
    {
        IpcrRaterRule::updateOrCreate(['match_type' => 'designation', 'match_id' => $this->pos['ACIDSA']->id], ['rater_type' => 'designation', 'rater_ref' => (string) $this->pos['COORD-ALP']->id]);

        $this->assertNotEmpty(app(RatingChainOverview::class)->health($this->term())['loops']);
        $nodes = $this->nodes();
        foreach ($nodes as $node) {
            for ($seen = [], $at = $node; $at['parent_key']; $at = $nodes[$at['parent_key']]) {
                $this->assertArrayNotHasKey($at['key'], $seen, 'cycle');
                $seen[$at['key']] = true;
            }
        }
    }

    public function test_health_lists_vacancies_double_holders_and_positions_without_a_rule(): void
    {
        $orphan = $this->designation('NEW-ROLE', 'Coordinatorship');
        $this->holds($this->person('Newcomer'), $orphan);
        $this->holds($this->person('First'), $this->pos['ACIDSA']);
        $this->holds($this->person('Second'), $this->pos['ACIDSA']);

        $health = app(RatingChainOverview::class)->health($this->term());

        $this->assertContains('COORD-ALP', $health['vacant']);
        $this->assertSame(['ACIDSA (First, Second)'], $health['two_holders']);
        $this->assertSame(['NEW-ROLE'], $health['no_rule']);
        $this->assertSame([], $health['no_rater']);
    }

    public function test_health_counts_work_plans_still_unmapped(): void
    {
        $mapped = $this->plan('Mapped', ['rated_by' => 'Division Chief']);
        $this->plan('Unmapped', ['rated_by' => 'QMR']);
        $this->plan('Blank');
        IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $mapped->id, 'rater_type' => 'supervisor']);

        $this->assertSame(1, app(RatingChainOverview::class)->health($this->term())['unmapped_plans']);
    }
}

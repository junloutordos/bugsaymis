<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use Database\Seeders\PraiseAwardTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardTypeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_exactly_sixteen_award_types(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(16, PraiseAwardType::count());
    }

    public function test_scored_award_types_criteria_weights_sum_to_one_hundred(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $scoredTypes = PraiseAwardType::where('scoring_mode', PraiseAwardType::SCORING_SCORED)->get();
        $this->assertGreaterThan(0, $scoredTypes->count());

        foreach ($scoredTypes as $type) {
            $sum = $type->criteria()->sum('weight');
            $this->assertEquals(100.0, (float) $sum, "Award type {$type->code} criteria weights sum to {$sum}, not 100");
        }
    }

    public function test_eligibility_only_award_types_have_no_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        foreach (['LOYALTY', 'SERVICE'] as $code) {
            $type = PraiseAwardType::where('code', $code)->firstOrFail();
            $this->assertTrue($type->isEligibilityOnly());
            $this->assertSame(0, $type->criteria()->count());
        }
    }

    public function test_best_org_unit_is_a_team_award(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame('team', PraiseAwardType::where('code', 'BEST-ORG-UNIT')->value('category'));
    }

    public function test_seeder_is_idempotent(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(16, PraiseAwardType::count());
        $this->assertSame(3, PraiseAwardType::where('code', 'OUTSTANDING-L1')->firstOrFail()->criteria()->count());
    }

    public function test_teaching_level_2_requires_five_years(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(5, PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->value('min_years_employed'));
    }

    public function test_research_impact_is_a_classification_award_with_no_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'RESEARCH-IMPACT')->firstOrFail();
        $this->assertTrue($type->isClassification());
        $this->assertSame(0, $type->criteria()->count());
        $this->assertSame('h_index', $type->classification_rule['field']);
        $this->assertCount(3, $type->classification_rule['bands']);
    }

    public function test_sti_innovations_has_exact_rater_composition(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'STI-INNOVATIONS')->firstOrFail();
        // assertEquals (not assertSame): MySQL's JSON storage format reorders object
        // members internally (by key length, then lexicographically), so key order is
        // not preserved on read-back even though the seeded data is correct.
        $this->assertEquals(['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1], $type->rater_composition);
    }

    public function test_community_impact_weights_are_normalized_to_sum_to_one_hundred(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'COMMUNITY-IMPACT')->firstOrFail();
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
        $this->assertSame(['community_impact_rater' => 3], $type->rater_composition);
    }

    public function test_kagadlingan_has_three_manual_entry_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'KAGADLINGAN')->firstOrFail();
        $manualEntryCount = $type->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry')->count();
        $this->assertSame(3, $manualEntryCount);
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
    }

    public function test_sti_patents_and_publication_are_simple_general_committee_awards(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        foreach (['STI-PATENTS', 'PUBLICATION'] as $code) {
            $type = PraiseAwardType::where('code', $code)->firstOrFail();
            $this->assertSame(PraiseAwardType::SCORING_SCORED, $type->scoring_mode);
            $this->assertFalse($type->hasRaterComposition());
            $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
        }
    }

    public function test_teaching_excellence_has_twelve_leaf_criteria_summing_to_one_hundred(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $this->assertSame(12, $type->criteria()->count());
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
    }

    public function test_teaching_excellence_scoring_methods_match_the_rubric(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $methods = $type->criteria->pluck(null, 'label')->map(fn ($c) => $c->scoringMethod());

        $this->assertSame('weighted_source_average', $methods['Ethics and Integrity']);
        $this->assertSame('point_lookup', $methods['Level of Education']);
        $this->assertSame('rank_normalized', $methods['Leadership']);
        $this->assertSame('rater_average', $methods['Teaching Innovations']);
    }

    public function test_teaching_excellence_has_three_manual_entry_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $manualEntryLabels = $type->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry')->pluck('label')->sort()->values();

        $this->assertSame(['Ethics and Integrity', 'Level of Education', 'Teaching Effectiveness'], $manualEntryLabels->toArray());
    }

    public function test_teaching_effectiveness_has_a_ten_percent_participation_rule(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $criterion = $type->criteria->firstWhere('label', 'Teaching Effectiveness');

        $this->assertSame(['type' => 'percentage', 'value' => 10], $criterion->participationRule());
    }

    public function test_kagadlingan_manual_entry_criteria_require_all_respondents(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'KAGADLINGAN')->firstOrFail();
        $manualEntryCriteria = $type->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry');

        $this->assertCount(3, $manualEntryCriteria);
        foreach ($manualEntryCriteria as $criterion) {
            $this->assertSame(['type' => 'all_respondents'], $criterion->participationRule());
        }
    }
}

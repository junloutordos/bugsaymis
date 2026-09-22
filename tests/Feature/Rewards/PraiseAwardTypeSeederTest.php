<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use Database\Seeders\PraiseAwardTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardTypeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_exactly_ten_award_types(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(10, PraiseAwardType::count());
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

        $this->assertSame(10, PraiseAwardType::count());
        $this->assertSame(3, PraiseAwardType::where('code', 'OUTSTANDING-L1')->firstOrFail()->criteria()->count());
    }

    public function test_teaching_level_2_requires_five_years(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(5, PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->value('min_years_employed'));
    }
}

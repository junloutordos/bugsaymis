<?php

namespace Tests\Unit\TeacherEvaluation;

use App\Services\TeacherEvaluation\ScoringService;
use PHPUnit\Framework\TestCase;

class ScoringServiceTest extends TestCase
{
    private function sections(): array
    {
        return [
            ['id' => 1, 'weight' => 3, 'item_ids' => [1, 2, 3]],
            ['id' => 2, 'weight' => 3, 'item_ids' => [4, 5, 6]],
            ['id' => 3, 'weight' => 5, 'item_ids' => [7, 8, 9, 10, 11]],
            ['id' => 4, 'weight' => 4, 'item_ids' => [12, 13, 14, 15]],
            ['id' => 5, 'weight' => 4, 'item_ids' => [16, 17, 18, 19]],
            ['id' => 6, 'weight' => 2, 'item_ids' => [20, 21]],
        ];
    }

    public function test_ganzon_stem_research_1_gwa_matches_the_official_sheet(): void
    {
        $svc = new ScoringService();
        // Section means exactly as printed on the CID result sheet.
        $sectionMeans = [1 => 4.74, 2 => 4.77, 3 => 4.77, 4 => 4.77, 5 => 4.77, 6 => 4.80];

        $this->assertSame(4.77, $svc->round($svc->gwa($sectionMeans, $this->sections())));
    }

    public function test_item_means_roll_up_to_section_means_within_print_rounding(): void
    {
        $svc = new ScoringService();
        $items = [
            1 => 4.75, 2 => 4.73, 3 => 4.75, 4 => 4.77, 5 => 4.78, 6 => 4.78,
            7 => 4.72, 8 => 4.74, 9 => 4.77, 10 => 4.80, 11 => 4.81,
            12 => 4.77, 13 => 4.76, 14 => 4.79, 15 => 4.78,
            16 => 4.81, 17 => 4.79, 18 => 4.76, 19 => 4.73, 20 => 4.81, 21 => 4.79,
        ];

        $means = $svc->sectionMeans($items, $this->sections());

        $this->assertEqualsWithDelta(4.74, $means[1], 0.01);
        $this->assertEqualsWithDelta(4.77, $means[3], 0.01);
        $this->assertEqualsWithDelta(4.80, $means[6], 0.01);
        $this->assertSame(4.77, $svc->round($svc->gwa($means, $this->sections())));
    }

    public function test_gwa_equals_the_mean_of_all_items_because_weights_are_item_counts(): void
    {
        $svc = new ScoringService();
        $items = array_combine(range(1, 21), array_map(fn ($i) => 3 + ($i % 3) * 0.5, range(1, 21)));
        $sections = $this->sections();

        $gwa = $svc->gwa($svc->sectionMeans($items, $sections), $sections);

        $this->assertEqualsWithDelta(array_sum($items) / 21, $gwa, 1e-9);
    }

    public function test_missing_items_and_empty_input_return_null_not_a_division_error(): void
    {
        $svc = new ScoringService();

        $this->assertNull($svc->gwa($svc->sectionMeans([], $this->sections()), $this->sections()));
        $this->assertNull($svc->weightedOverall([]));
        $this->assertNull($svc->round(null));
    }

    public function test_overall_mean_is_respondent_weighted(): void
    {
        $svc = new ScoringService();

        // 4.77 (many respondents) and 4.87 (few) must not average to 4.82.
        $overall = $svc->weightedOverall([['mean' => 4.77, 'weight' => 70], ['mean' => 4.87, 'weight' => 30]]);

        $this->assertSame(4.80, $svc->round($overall));
    }
}

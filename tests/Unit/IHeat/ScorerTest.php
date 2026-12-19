<?php

namespace Tests\Unit\IHeat;

use App\Services\IHeat\DefaultRubric;
use App\Services\IHeat\Scorer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ScorerTest extends TestCase
{
    private const TYPES = ['biological', 'chemical', 'physical', 'radiological', 'mechanical_electrical', 'environmental', 'disaster_emergency'];

    private function answers(int $a, array|int $b, int $c, int $d, array $e = []): array
    {
        $levels = is_array($b) ? $b : array_fill(0, 7, $b);

        return ['a' => $a, 'b' => array_combine(self::TYPES, $levels), 'c' => $c, 'd' => $d, 'e' => $e];
    }

    private function score(array $answers): array
    {
        return (new Scorer)->score(DefaultRubric::get(), $answers);
    }

    public function test_workbook_sample_scores_high(): void
    {
        $r = $this->score($this->answers(4, [2, 5, 2, 1, 1, 1, 1], 5, 1));

        $this->assertSame(5, $r['b']);
        $this->assertSame(1, $r['e']);
        $this->assertSame(3.15, $r['index']);
        $this->assertSame('High Risk', $r['category']);
    }

    public function test_boundary_exactly_three_is_low(): void
    {
        // E band 3 = 3 points: one deployment (2) + one location (1).
        $r = $this->score($this->answers(3, 3, 3, 3, ['emergency_deployment', 'gida']));

        $this->assertSame(3, $r['e']);
        $this->assertSame(3.0, $r['index']);
        $this->assertSame('Low Risk', $r['category']);
    }

    public function test_just_above_three_is_high(): void
    {
        $r = $this->score($this->answers(3, 3, 2, 4, ['emergency_deployment', 'gida']));

        $this->assertSame(3.05, $r['index']);
        $this->assertSame('High Risk', $r['category']);
    }

    public function test_all_ones_is_one_low(): void
    {
        $r = $this->score($this->answers(1, 1, 1, 1));
        $this->assertSame(1.0, $r['index']);
        $this->assertSame('Low Risk', $r['category']);
    }

    public function test_all_fives_is_five_high(): void
    {
        $all = ['emergency_deployment', 'disaster_response', 'epidemic_response', 'gida', 'remote_island', 'strife_areas', 'state_of_calamity',
            'confined_spaces', 'elevated_work', 'night_operations', 'adverse_weather', 'outside_50km', 'hazardous_route'];
        $r = $this->score($this->answers(5, 5, 5, 5, $all));

        $this->assertSame(16, $r['e_points']);
        $this->assertSame(5.0, $r['index']);
        $this->assertSame('High Risk', $r['category']);
    }

    public function test_b_uses_highest(): void
    {
        $this->assertSame(4, $this->score($this->answers(1, [1, 1, 4, 1, 2, 1, 3], 1, 1))['b']);
    }

    /** @dataProvider eCases */
    public function test_e_points_and_bands(array $checked, int $points, int $band): void
    {
        $r = $this->score($this->answers(1, 1, 1, 1, $checked));
        $this->assertSame($points, $r['e_points']);
        $this->assertSame($band, $r['e']);
    }

    public static function eCases(): array
    {
        return [
            'none'                    => [[], 0, 1],
            'one location'            => [['gida'], 1, 2],
            'two deployment'          => [['emergency_deployment', 'disaster_response'], 4, 3],
            'one deployment + one'    => [['emergency_deployment', 'night_operations'], 3, 3],
            'three deployment'        => [['emergency_deployment', 'disaster_response', 'epidemic_response'], 6, 4],
            'seven points'            => [['emergency_deployment', 'disaster_response', 'epidemic_response', 'gida'], 7, 5],
        ];
    }

    public function test_missing_hazard_type_throws(): void
    {
        $a = $this->answers(1, 1, 1, 1);
        unset($a['b']['chemical']);
        $this->expectException(InvalidArgumentException::class);
        $this->score($a);
    }

    public function test_out_of_range_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->score($this->answers(6, 1, 1, 1));
    }

    public function test_unknown_condition_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->score($this->answers(1, 1, 1, 1, ['not_a_condition']));
    }

    public function test_weights_must_be_whole_percents_totalling_100(): void
    {
        (new Scorer)->validateWeights(['a' => 25, 'b' => 25, 'c' => 10, 'd' => 15, 'e' => 25]);
        $this->addToAssertionCount(1);

        foreach ([['a' => 24.5, 'b' => 25.5, 'c' => 10, 'd' => 15, 'e' => 25], ['a' => 25, 'b' => 25, 'c' => 10, 'd' => 15, 'e' => 24]] as $bad) {
            try {
                (new Scorer)->validateWeights($bad);
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

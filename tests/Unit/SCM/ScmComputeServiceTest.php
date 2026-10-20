<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class ScmComputeServiceTest extends TestCase
{
    private ScmComputeService $c;
    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = new ScmComputeService();
        $this->rules = new ScmRules();
    }

    private function weights(): array
    {
        return ['sci' => 1.7, 'res2' => 2.0, 'math' => 1.0, 'elec' => 1.7, 'eng' => 1.0, 'fil' => 1.0, 'soc' => 1.0];
    }

    public function test_trunc_floors_not_rounds(): void
    {
        $this->assertSame(1.526, $this->c->trunc(1.526595, 3));
        $this->assertSame(1.52, $this->c->trunc(1.526, 2));
    }

    public function test_smct_and_gwa_match_g11_workbook_student_1(): void
    {
        $g = ['sci' => 1.75, 'res2' => 1.25, 'math' => 2.0, 'elec' => 1.25, 'eng' => 1.5, 'fil' => 1.5, 'soc' => 1.75];
        $w = $this->weights();
        $smctSlots = array_intersect_key($w, array_flip(['sci', 'res2', 'math', 'elec']));

        $this->assertSame(1.5, $this->c->weightedAverage(array_intersect_key($g, $smctSlots), $smctSlots));
        $this->assertSame(1.526, $this->c->weightedAverage($g, $w));
    }

    public function test_smct_and_gwa_match_g11_workbook_student_2(): void
    {
        $g = ['sci' => 1.5, 'res2' => 1.25, 'math' => 2.25, 'elec' => 1.5, 'eng' => 1.25, 'fil' => 1.75, 'soc' => 1.75];
        $w = $this->weights();
        $smctSlots = array_intersect_key($w, array_flip(['sci', 'res2', 'math', 'elec']));

        $this->assertSame(1.539, $this->c->weightedAverage(array_intersect_key($g, $smctSlots), $smctSlots));
        $this->assertSame(1.553, $this->c->weightedAverage($g, $w));
    }

    public function test_missing_grade_yields_null_not_zero(): void
    {
        $g = ['sci' => 1.5, 'res2' => null, 'math' => 2.0, 'elec' => 1.5, 'eng' => 1.0, 'fil' => 1.0, 'soc' => 1.0];
        $this->assertNull($this->c->weightedAverage($g, $this->weights()));
    }

    public function test_standing_thresholds(): void
    {
        $this->assertSame('Good Standing', $this->c->standing(0, $this->rules));
        $this->assertSame('Good Standing', $this->c->standing(7.9, $this->rules));
        $this->assertSame('Probationary', $this->c->standing(8, $this->rules));
        $this->assertSame('Probationary', $this->c->standing(12.9, $this->rules));
        $this->assertSame('Termination', $this->c->standing(13, $this->rules));
    }

    public function test_directors_list_uses_truncated_gwa_at_1_50(): void
    {
        $this->assertTrue($this->c->qualifiesDirectorsList(1.45, 0, $this->rules));
        $this->assertTrue($this->c->qualifiesDirectorsList(1.509, 7, $this->rules));   // trunc → 1.50
        $this->assertFalse($this->c->qualifiesDirectorsList(1.526, 0, $this->rules));  // workbook: 1.52 is NOT on the list
        $this->assertFalse($this->c->qualifiesDirectorsList(1.5, 7.2, $this->rules));  // too many unexcused points
        $this->assertFalse($this->c->qualifiesDirectorsList(null, 0, $this->rules));
    }

    public function test_meets_standard_is_2_25_with_attendance_cap(): void
    {
        $this->assertTrue($this->c->meetsStandard(2.25, 7, $this->rules));
        $this->assertFalse($this->c->meetsStandard(2.26, 0, $this->rules));
        $this->assertFalse($this->c->meetsStandard(2.0, 7.2, $this->rules));
        $this->assertFalse($this->c->meetsStandard(null, 0, $this->rules));
    }

    public function test_below_standard_applies_to_gwa_and_smct(): void
    {
        $this->assertTrue($this->c->isBelowStandard(2.3, $this->rules));
        $this->assertFalse($this->c->isBelowStandard(2.25, $this->rules));
        $this->assertFalse($this->c->isBelowStandard(null, $this->rules));
    }

    public function test_low_grade_is_2_75_or_worse(): void
    {
        $this->assertTrue($this->c->isLowGrade(2.75, $this->rules));               // the threshold itself is low
        $this->assertTrue($this->c->isLowGrade(2.76, $this->rules));
        $this->assertFalse($this->c->isLowGrade(2.74, $this->rules));
        $this->assertTrue($this->c->isLowGrade(3.0, $this->rules));
        $this->assertFalse($this->c->isLowGrade(2.5, $this->rules));
        $this->assertFalse($this->c->isLowGrade(null, $this->rules));
    }

    public function test_character_trait_summary_matches_concha_row(): void
    {
        $s = $this->c->characterTraitSummary(['VG', 'VG', 'VG', 'E', 'E', 'VG', 'VG']);
        $this->assertSame(['E' => 2, 'VG' => 5, 'NI' => 0, 'mode' => 'VG'], $s);
    }

    public function test_character_mode_tie_prefers_e_then_vg_then_ni(): void
    {
        $this->assertSame('E', $this->c->characterTraitSummary(['E', 'E', 'E', 'VG', 'VG', 'VG', 'NI'])['mode']);
        // E=2, VG=2, NI=2 → first max in E, VG, NI order is E
        $this->assertSame('E', $this->c->characterTraitSummary(['VG', 'VG', 'NI', 'NI', 'E', 'E'])['mode']);
        $this->assertNull($this->c->characterTraitSummary([])['mode']);
    }

    public function test_percent_guards_zero_denominator(): void
    {
        $this->assertSame(0.0, $this->c->percent(3, 0));
        $this->assertEqualsWithDelta(0.4, $this->c->percent(12, 30), 0.0001);
    }
}

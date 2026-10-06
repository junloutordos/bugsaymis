<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\StanineLookup;
use App\Services\ClassRecord\GradeComputationService;
use App\Services\SCM\ScmGradeSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmGradeSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
    }

    /** The SCM world is SY 2026-2027, so CIM 4.6 Rev 2 applies: percent → §3.3 Grade Equivalent. */
    private function ge(float $pct): float
    {
        return app(GradeComputationService::class)->percentToGradeEquivalent($pct)['gradeEquivalent'];
    }

    public function test_quarter_grade_matches_the_grader_for_the_score_percentage(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 90]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertSame(1.25, $out[$sid]['MATH 1']['grade']);          // 90% → 1.25 (§3.3); Q1 Final Grade = GE
        $this->assertSame('Math 1', $out[$sid]['MATH 1']['subject']);
        $this->assertFalse($out[$sid]['MATH 1']['compliance']);
    }

    public function test_student_with_no_scores_gets_null_not_a_failing_grade(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->makeScmClassRecord('Math 1', [$sid => null]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertArrayHasKey('MATH 1', $out[$sid]);
        $this->assertNull($out[$sid]['MATH 1']['grade']);
    }

    public function test_compliance_option_is_flagged_and_has_no_numeric_grade(): void
    {
        $item = $this->addSubjectItem('VAL ED 1', 'val ed');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->makeScmClassRecord('Val Ed 1', [$sid => 80], true);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertTrue($out[$sid]['VAL ED 1']['compliance']);
        $this->assertNull($out[$sid]['VAL ED 1']['grade']);
    }

    public function test_multi_pattern_slot_matches_whichever_subject_the_student_took(): void
    {
        $item = $this->addSubjectItem('SCIENCE CORE', 'biology|chemistry|physics');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->makeScmClassRecord('Chemistry 3', [$sid => 88]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertSame('Chemistry 3', $out[$sid]['SCIENCE CORE']['subject']);
    }

    public function test_rolling_running_grade_and_previous_quarter_in_details(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $record = $this->makeScmClassRecord('Math 1', [$sid => 90]);
        $this->makeScmClassRecord('Math 1', [$sid => 60], false, 100, 2, $record);

        $g1 = $this->ge(90.0);                                   // 1.25 — Q1 Final Grade
        $g2 = $this->ge(60.0);                                   // 2.50 — Q2 quarter GE
        $running2 = 2.00;                                        // (2.50 × ⅔) + (1.25 × ⅓) = 2.083 → transmuted 2.00 (§3.2)
        $this->assertSame(1.25, $g1);
        $this->assertSame(2.50, $g2);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 2, [$item]);
        $this->assertSame($running2, $out[$sid]['MATH 1']['grade']);
        $this->assertSame($record->id, $out[$sid]['MATH 1']['class_record_id']);

        $details = app(ScmGradeSource::class)->lowGradeDetails($record->id, $sid, 2);
        $this->assertSame($g1, $details['previous']);
        $this->assertSame('Written Work (100%)', $details['breakdown'][0]['label']);
        $this->assertSame('60/100', $details['breakdown'][0]['score']);
        $this->assertEqualsWithDelta(0.6, $details['breakdown'][0]['weighted'], 0.0001);
    }
}

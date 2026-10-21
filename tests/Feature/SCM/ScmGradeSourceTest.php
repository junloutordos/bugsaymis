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

    public function test_quarter_grading_option_override_is_used_not_the_record_default(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $record = $this->makeScmClassRecord('Math 1', [$sid => 90]);

        // Q1 now grades under a different option whose categories the record's default option never had.
        $override = \App\Models\ClassRecord\GradingOption::create(['name' => 'Override', 'is_active' => true, 'grading_mode' => 'numeric']);
        $cat = \App\Models\ClassRecord\GradingCategory::create([
            'grading_option_id' => $override->id, 'name' => 'Long Test', 'code' => 'LT', 'weight' => 1.0, 'max_assessments' => 5, 'sort_order' => 1,
        ]);
        $quarter = \App\Models\ClassRecord\ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 1)->first();
        $quarter->update(['grading_option_id' => $override->id]);
        \App\Models\ClassRecord\ClassRecordAssessment::where('class_record_quarter_id', $quarter->id)->update(['grading_category_id' => $cat->id]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertSame(1.25, $out[$sid]['MATH 1']['grade']);   // not a 0% / 5.0
    }

    public function test_ungraded_assessments_do_not_count_toward_the_grade(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $record = $this->makeScmClassRecord('Math 1', [$sid => 90]);

        $quarter = \App\Models\ClassRecord\ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 1)->first();
        $graded = \App\Models\ClassRecord\ClassRecordAssessment::where('class_record_quarter_id', $quarter->id)->first();
        // An ILA-style review: ungraded, no max score, no scores — it must not drag the percentage down.
        \App\Models\ClassRecord\ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $graded->grading_category_id,
            'assessment_type' => 'formative', 'is_graded' => false, 'is_major' => false,
            'assessment_number' => 2, 'title' => 'Review (ILA)', 'max_score' => 100, 'sort_order' => 2,
        ]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertSame(1.25, $out[$sid]['MATH 1']['grade']);
    }

    /** Queries forSection() runs for $subjects subjects, each a class record graded in Q1 and Q2. */
    private function queriesForSubjects(int $subjects): int
    {
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $items = [];
        for ($i = 1; $i <= $subjects; $i++) {
            $items[] = $this->addSubjectItem("SUBJ {$i}", "subj {$i}");
            $record = $this->makeScmClassRecord("Subj {$i}", [$sid => 90]);
            $this->makeScmClassRecord("Subj {$i}", [$sid => 80], false, 100, 2, $record);
        }

        $count = 0;
        \DB::listen(function () use (&$count) {
            $count++;
        });
        app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 2, $items);

        return $count;
    }

    public function test_query_count_does_not_grow_with_the_number_of_class_records(): void
    {
        $few = $this->queriesForSubjects(2);
        $many = $this->queriesForSubjects(8);

        // A packet covers ~17 class records; one lookup per record per quarter made the Packet page run ~190 queries.
        $this->assertLessThanOrEqual($few + 3, $many, "2 records ran {$few} queries but 8 ran {$many}: the per-record lookups are not batched");
    }
}

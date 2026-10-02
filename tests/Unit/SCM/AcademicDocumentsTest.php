<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\AcademicDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class AcademicDocumentsTest extends TestCase
{
    use BuildsScmData;

    private AcademicDocuments $docs;

    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = new AcademicDocuments(new ScmComputeService());
        $this->rules = new ScmRules();
    }

    public function test_grading_sheet_lists_cells_and_truncated_gwa(): void
    {
        $d = $this->docs->gradingSheet($this->scmData());

        $this->assertSame(['MATH 1', 'ENGLISH 1'], $d['columns']);
        $this->assertSame(['MATH 1'], $d['smct_labels']);
        $this->assertSame(1.25, $d['males'][0]['cells']['MATH 1']['grade']);
        $this->assertSame(1.25, $d['males'][0]['trunc']);
        $this->assertSame(1, $d['males'][0]['no']);
        $this->assertSame(1, $d['females'][0]['no']);                               // numbering restarts for females
        $this->assertNull($d['females'][1]['cells']['MATH 1']['grade']);            // DELTA has no MATH 1 row
        $this->assertNull($d['females'][1]['gwa']);
    }

    public function test_directors_list_is_alphabetical_with_scholar_labels_and_footer(): void
    {
        $data = $this->scmData();
        $data['students'][1]['gwa'] = 1.45;                                          // BRAVO now qualifies too…
        $data['students'][1]['gwa_display'] = 1.45;
        $d = $this->docs->directorsList($data, $this->rules);

        $this->assertSame(['ALPHA, Al X.', 'BRAVO, Bo X.'], array_column($d['males'], 'name'));
        $this->assertSame('City Scholar', $d['males'][0]['scholar']);
        $this->assertSame('Regional Scholar', $d['males'][1]['scholar']);
        $this->assertSame(1.25, $d['males'][0]['average']);
        $this->assertSame([], $d['females']);
        $this->assertSame('(Male - 2 , Female - 0)', $d['footer']);
    }

    public function test_directors_list_excludes_students_over_the_attendance_cap_or_without_a_gwa(): void
    {
        $data = $this->scmData();
        $data['students'][0]['unexcused_points'] = 7.2;                              // ALPHA: great GWA but too many points
        $d = $this->docs->directorsList($data, $this->rules);

        $this->assertSame([], $d['males']);
        $this->assertSame([], $d['females']);                                        // DELTA has no GWA
    }

    public function test_low_grade_summary_counts_distinct_students(): void
    {
        $data = $this->scmData();
        $data['students'][2]['grades']['ENGLISH 1']['grade'] = 2.9;                  // CHARLIE now has two low subjects

        $d = $this->docs->lowGradeSummary($data, $this->rules);

        $this->assertCount(2, $d['rows']);
        $this->assertSame(['MATH 1', 'ENGLISH 1'], array_map(fn ($r) => $r['subject'] === 'Math 1' ? 'MATH 1' : 'ENGLISH 1', $d['rows']));
        $this->assertSame(2.0, $d['rows'][0]['total_units']);                        // two 1.0-unit subjects
        $this->assertSame(['male' => 0, 'female' => 1], $d['count']);                // one student, not two
        $this->assertSame('(MALE - 0 , FEMALE - 1 )', $d['footer']);
        $this->assertFalse($d['none']);
    }

    public function test_low_grade_summary_none_when_nobody_is_low(): void
    {
        $data = $this->scmData();
        $data['students'][2]['grades']['MATH 1']['grade'] = 2.0;

        $this->assertTrue($this->docs->lowGradeSummary($data, $this->rules)['none']);
    }

    public function test_smct_gwa_summary_flags_below_standard_and_merges_the_narrative(): void
    {
        $data = $this->scmData();

        $without = $this->docs->smctGwaSummary($data, $this->rules, []);
        $this->assertCount(1, $without['rows']);                                     // only CHARLIE: SMCT 3.0 / GWA 2.5; BRAVO is exactly 2.25
        $this->assertSame('CHARLIE, Cy X.', $without['rows'][0]['name']);
        $this->assertSame([['subject' => 'Math 1', 'units' => 1.0, 'grade' => 3.0]], $without['rows'][0]['subjects']);
        $this->assertTrue($without['rows'][0]['needs_narrative']);

        $with = $this->docs->smctGwaSummary($data, $this->rules, [
            '3|smct_gwa|' => ['problem' => 'Struggles with fractions', 'actions_adviser' => 'Peer tutoring', 'actions_teacher' => 'Remedial quiz'],
        ]);
        $this->assertSame('Struggles with fractions', $with['rows'][0]['problem']);
        $this->assertSame('Peer tutoring', $with['rows'][0]['actions_adviser']);
        $this->assertFalse($with['rows'][0]['needs_narrative']);
        $this->assertSame('(MALE - 0 , FEMALE - 1 )', $with['footer']);
    }

    public function test_low_grade_report_entry_has_breakdown_previous_grade_and_actions(): void
    {
        $data = $this->scmData();
        $data['students'][2]['low_details']['MATH 1'] = [
            'previous' => 2.5,
            'breakdown' => [['label' => 'Written Work (100%)', 'score' => '60/100', 'weighted' => 0.6]],
        ];

        $d = $this->docs->lowGradeReport($data, $this->rules, [
            '3|low_grade|MATH 1' => ['reasons' => 'Overslept', 'actions_adviser' => 'Parent conference', 'observable_academic' => 'Late submissions'],
        ]);

        $this->assertCount(1, $d['entries']);
        $e = $d['entries'][0];
        $this->assertSame([3, 'MATH 1', 'CHARLIE, Cy X.', 'Math 1', 3.0, 2.5], [$e['student_id'], $e['subject_key'], $e['name'], $e['subject'], $e['present_grade'], $e['previous_grade']]);
        $this->assertSame('60/100', $e['breakdown'][0]['score']);
        $this->assertSame('Overslept', $e['reasons']);
        $this->assertSame('Parent conference', $e['actions']['adviser']);
        $this->assertSame('', $e['actions']['dorm_manager']);
        $this->assertSame('Late submissions', $e['observable']['academic']);
        $this->assertFalse($e['needs_narrative']);
        $this->assertFalse($d['none']);
    }

    public function test_compliance_subjects_are_never_low_grades(): void
    {
        $data = $this->scmData();
        $data['students'][2]['grades']['MATH 1'] = ['grade' => null, 'subject' => 'Math 1', 'compliance' => true, 'class_record_id' => 1];

        $this->assertTrue($this->docs->lowGradeSummary($data, $this->rules)['none']);
        $this->assertTrue($this->docs->lowGradeReport($data, $this->rules, [])['none']);
    }
}

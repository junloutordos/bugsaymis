<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\AcademicDocuments;
use App\Services\SCM\Documents\AttendanceDocuments;
use App\Services\SCM\Documents\BehaviorDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmDocumentTables;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class ScmDocumentTablesTest extends TestCase
{
    use BuildsScmData;

    private function viewModel(): array
    {
        $c = new ScmComputeService();
        $data = $this->scmData();
        $rules = new ScmRules();
        $att = new AttendanceDocuments($c);
        $acad = new AcademicDocuments($c);
        $beh = new BehaviorDocuments($c);

        return [
            'meta' => $data['meta'],
            'documents' => [
                'class_profile' => $att->classProfile($data, $rules),
                'attendance_graph' => $att->attendanceGraph($data),
                'attendance_infraction' => $att->attendanceInfraction($data),
                'attendance_summary' => $att->attendanceSummary($data),
                'unexcused_summary' => $att->unexcusedSummary($data, $rules),
                'grading_sheet' => $acad->gradingSheet($data),
                'directors_list' => $acad->directorsList($data, $rules),
                'low_grade_summary' => $acad->lowGradeSummary($data, $rules),
                'low_grade_report' => $acad->lowGradeReport($data, $rules, []),
                'smct_gwa_summary' => $acad->smctGwaSummary($data, $rules, []),
                'anecdotal_report' => $beh->anecdotalReport($data, $rules, []),
                'academic_behavior_summary' => $beh->academicBehaviorSummary($data),
                'character_rating' => $beh->characterRating($data, []),
            ],
        ];
    }

    public function test_every_document_yields_tables_whose_rows_cover_all_column_keys(): void
    {
        $tables = ScmDocumentTables::forViewModel($this->viewModel());

        $this->assertSame(13, count($tables));
        foreach ($tables as $key => $list) {
            foreach ($list as $t) {
                $this->assertNotEmpty($t['columns'], "{$key} has columns");
                $keys = array_column($t['columns'], 'key');
                $this->assertSame(count($keys), count(array_unique($keys)), "{$key} column keys are unique");
                foreach ($t['rows'] as $row) {
                    if (isset($row['_heading'])) {
                        continue;
                    }
                    $this->assertSame([], array_diff($keys, array_keys($row)), "{$key} row is missing a column key");
                }
            }
        }
    }

    public function test_grading_sheet_is_one_alphabetical_list_without_sex_headings(): void
    {
        $t = ScmDocumentTables::forViewModel($this->viewModel())['grading_sheet'][0];

        $this->assertNotContains('sex', array_column($t['columns'], 'key'));
        $this->assertSame([], array_filter($t['rows'], fn ($r) => isset($r['_heading'])));
        $names = array_column($t['rows'], 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        $this->assertSame(range(1, count($names)), array_column($t['rows'], 'no'));
    }

    public function test_class_profile_table(): void
    {
        $t = ScmDocumentTables::forViewModel($this->viewModel())['class_profile'][0];

        $this->assertSame(['label', 'male', 'female', 'total', 'pct'], array_column($t['columns'], 'key'));
        $this->assertSame('ACADEMIC', $t['rows'][0]['_heading']);
        $this->assertStringContainsString('No. of students in class: 4 (2 male, 2 female)', $t['notes'][0]);
    }

    public function test_attendance_summary_has_a_student_table_and_a_sex_summary_table(): void
    {
        $tables = ScmDocumentTables::forViewModel($this->viewModel())['attendance_summary'];

        $this->assertCount(2, $tables);
        $this->assertContains('m_2026-07', array_column($tables[0]['columns'], 'key'));
        $this->assertSame('T', $tables[1]['rows'][0]['code']);
    }

    public function test_character_rating_is_the_full_dense_grid(): void
    {
        $t = ScmDocumentTables::forViewModel($this->viewModel())['character_rating'][0];

        $this->assertTrue($t['dense']);
        $this->assertCount(2 + 7 * 7 + 7, $t['columns']);                            // no, name, 7 × 7 rater cells, then 7 trait-mode columns A–G
        $this->assertSame('A1', $t['columns'][2]['label']);
        $this->assertSame('G7', $t['columns'][50]['label']);                         // last rater cell of the last trait
        $this->assertSame(['A mode', 'B mode', 'C mode', 'D mode', 'E mode', 'F mode', 'G mode'], array_column(array_slice($t['columns'], 51), 'label'));
        $labels = array_column($t['columns'], 'label');
        $this->assertNotContains('Overall', $labels);                               // no E/VG/NI counts or overall column any more
        $this->assertNotContains('NI', $labels);
    }

    public function test_low_grade_report_yields_one_table_per_entry(): void
    {
        $data = $this->viewModel();

        $this->assertCount(1, ScmDocumentTables::forViewModel($data)['low_grade_report']);   // CHARLIE / MATH 1
        $this->assertStringContainsString('CHARLIE', ScmDocumentTables::forViewModel($data)['low_grade_report'][0]['title']);
    }

    public function test_grades_truncate_to_two_decimals_never_round_up(): void
    {
        $this->assertSame(89.99, ScmDocumentTables::truncGrade(89.996));
        $this->assertSame(1.52, ScmDocumentTables::truncGrade(1.526));
        $this->assertSame('89.99', ScmDocumentTables::gradeText(89.999));
        $this->assertSame('', ScmDocumentTables::gradeText(null));
    }

    public function test_format(): void
    {
        $this->assertSame('1.50', ScmDocumentTables::format('g2', 1.5));
        $this->assertSame('1.52', ScmDocumentTables::format('g2', 1.52));
        $this->assertSame('25.0%', ScmDocumentTables::format('pct', 0.25));
        $this->assertSame('Comp', ScmDocumentTables::format('g2', 'Comp'));
        $this->assertSame('', ScmDocumentTables::format('g3', null));
        $this->assertSame('✓', ScmDocumentTables::format('text', true));
        $this->assertSame('', ScmDocumentTables::format('text', false));
        $this->assertSame('7', ScmDocumentTables::format('int', 7));
    }
}

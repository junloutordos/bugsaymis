<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordExcelService;
use App\Services\ClassRecord\ClassRecordPdfService;
use App\Services\Registrar\StudentTranscriptService;
use Database\Seeders\StanineLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\SCM\BuildsScmWorld;
use Tests\TestCase;

/**
 * CIM 4.6 Grading System V2 Rev 2 through the real endpoints and exports.
 * Student scores 86 / 78 / 90 / 96 → GE 1.50 / 1.75 / 1.25 / 1.00 →
 * Final Grades 1.50 / 1.75 / 1.50 / 1.25 (averages 1.666, 1.416, 1.166).
 */
class ClassRecordGradingV2Test extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ClassRecord $record;

    private int $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($this->sid);

        $this->record = $this->makeScmClassRecord('Math 1', [$this->sid => 86]);
        foreach ([2 => 78, 3 => 90, 4 => 96] as $q => $score) {
            $this->makeScmClassRecord('Math 1', [$this->sid => $score], false, 100, $q, $this->record);
        }
    }

    private function teacher(): User
    {
        return User::findOrFail($this->record->teacher_id);
    }

    public function test_quarter_grades_endpoint_returns_the_cumulative_breakdown(): void
    {
        $q1 = $this->actingAs($this->teacher())
            ->getJson(route('class-records.quarters.grades', [$this->record->id, 1]))->assertOk()->json();
        $this->assertSame('v2', $q1['gradingScheme']);
        $this->assertEquals(1.50, $q1['students'][0]['gradeEquivalent']);
        $this->assertEquals(1.50, $q1['students'][0]['runningGrade']);
        $this->assertNull($q1['students'][0]['average']);

        $q2 = $this->actingAs($this->teacher())
            ->getJson(route('class-records.quarters.grades', [$this->record->id, 2]))->assertOk()->json()['students'][0];
        $this->assertEquals(1.75, $q2['gradeEquivalent']);
        $this->assertEquals(1.50, $q2['previousGrade']);
        $this->assertEquals(1.666, $q2['average']);
        $this->assertEquals(1.75, $q2['runningGrade']);
        $this->assertSame('Good', $q2['runningAdjectival']);
    }

    public function test_transcript_lists_each_final_grade_and_annual_is_q4(): void
    {
        $m = new \ReflectionMethod(StudentTranscriptService::class, 'computeGradeForRecord');
        $m->setAccessible(true);
        $row = $m->invoke(app(StudentTranscriptService::class), $this->record, $this->sid, []);

        $this->assertEquals([1.50, 1.75, 1.50, 1.25], [$row['q1_ge'], $row['q2_ge'], $row['q3_ge'], $row['q4_ge']]);
        $this->assertEquals(1.25, $row['final_ge']);
        $this->assertSame('Passed', $row['remarks']);
    }

    public function test_pdf_html_shows_the_cumulative_columns(): void
    {
        $service = app(ClassRecordPdfService::class);
        $this->record->load(['gradingOption.categories', 'quarters.assessments.gradingCategory', 'quarters.students.scores']);
        $q3 = $this->record->quarters->firstWhere('quarter', 3);

        $m = new \ReflectionMethod($service, 'buildNumericQuarterHtml');
        $m->setAccessible(true);
        $html = $m->invoke($service, $this->record, $q3);

        foreach (['>Q3<', '>Q2<', 'Final Grade', '× 2/3', '× 1/3', 'Sum'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('0.83', $html);   // 1.25 × 2/3, shown to 2dp
        $this->assertStringContainsString('0.58', $html);   // 1.75 × 1/3, shown to 2dp
        $this->assertStringContainsString('1.416', $html);    // sum, truncated (not rounded to 1.417)
        $this->assertStringNotContainsString('R.GE', $html);
        // Percentages always carry 2 decimals — round() would have printed 86% / 78%
        $this->assertStringContainsString('90.00%', $html);   // Q3 score 90 → category % and TW%
        $this->assertDoesNotMatchRegularExpression('/<td[^>]*>\d+(\.\d)?%</', $html);
    }

    public function test_pdf_html_shows_t_and_weighted_percentage_columns_per_category(): void
    {
        $service = app(ClassRecordPdfService::class);
        $this->record->load(['gradingOption.categories', 'quarters.assessments.gradingCategory', 'quarters.students.scores']);
        $q3 = $this->record->quarters->firstWhere('quarter', 3);

        $m = new \ReflectionMethod($service, 'buildNumericQuarterHtml');
        $m->setAccessible(true);
        $html = $m->invoke($service, $this->record, $q3);

        $cats = $this->record->gradingOption->categories->count();
        $this->assertSame($cats, substr_count($html, '>W%</th>'));
        $this->assertSame($cats, substr_count($html, '>T</th>'));
    }

    public function test_pdf_header_shows_full_score_and_weight_under_percent_columns(): void
    {
        $service = app(ClassRecordPdfService::class);
        $this->record->load(['gradingOption.categories', 'quarters.assessments.gradingCategory', 'quarters.students.scores']);
        $q3 = $this->record->quarters->firstWhere('quarter', 3);

        $m = new \ReflectionMethod($service, 'buildNumericQuarterHtml');
        $m->setAccessible(true);
        $html = $m->invoke($service, $this->record, $q3);

        $cats = $this->record->gradingOption->categories;
        // One "100%" under every % column, plus one under W% for any category weighted 100%
        $expected = $cats->count() + $cats->filter(fn ($c) => round($c->weight * 100) === 100.0)->count();
        $this->assertSame($expected, preg_match_all('/font-size:5\.5pt; color:#555;">100%<\/th>/', $html));
        foreach ($cats as $cat) {
            $this->assertStringContainsString('color:#555;">'.round($cat->weight * 100).'%</th>', $html);
        }
    }

    public function test_pdf_and_excel_exports_generate_for_a_cumulative_quarter(): void
    {
        $pdf = app(ClassRecordPdfService::class)->exportQuarter($this->record, 2);   // raw PDF bytes
        $this->assertStringStartsWith('%PDF', $pdf);

        $xlsx = app(ClassRecordExcelService::class)->exportQuarter($this->record, 2);
        $ws = IOFactory::load($xlsx)->getActiveSheet();
        $cells = [];
        foreach ($ws->toArray(null, true, false) as $row) {
            foreach ($row as $v) {
                if ($v !== null && $v !== '') {
                    $cells[] = $v;
                }
            }
        }
        foreach (['Q2', 'Q1', 'Final Grade', 'Sum'] as $label) {
            $this->assertContains($label, $cells);
        }
        $this->assertContains(1.666, $cells);
        $this->assertContains(1.75, $cells);
    }

    public function test_school_years_before_2026_keep_the_legacy_stanine_grading(): void
    {
        $old = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-06-01', 'end_date' => '2026-03-31',
            'is_current' => false, 'status' => 'active',
        ]);
        $this->record->update(['school_year_id' => $old->id, 'school_year' => $old->name]);
        $this->seed(StanineLookupSeeder::class);   // the SCM world seeds a synthetic table; use the real one

        $row = $this->actingAs($this->teacher())
            ->getJson(route('class-records.quarters.grades', [$this->record->fresh()->id, 1]))->assertOk()->json();

        $this->assertSame('legacy', $row['gradingScheme']);
        $this->assertEquals(1.52, $row['students'][0]['runningGrade']);   // 86% → stanine 1.520, not the §3.3 1.50
    }
}

<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\AuditLog;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReportServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny and clear', 'More icebreakers'], ['Helpful', null]]);
        $this->respondAll($a, 3, [['Nice', null], [null, 'Be louder']]);
        $this->finalizePeriod($this->period);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    public function test_date_range_formats_same_month_and_cross_month_ranges(): void
    {
        $svc = app(ReportService::class);

        $this->assertSame('March 9–11, 2026', $svc->dateRange($this->period));
        $this->period->update(['opens_on' => '2026-03-30', 'closes_on' => '2026-04-02']);
        $this->assertSame('March 30, 2026 – April 2, 2026', $svc->dateRange($this->period->fresh()));
        $this->period->update(['opens_on' => null, 'closes_on' => null]);
        $this->assertSame('', $svc->dateRange($this->period->fresh()));
    }

    public function test_result_sheet_shows_comments_to_cid_but_withholds_them_from_small_class_teachers(): void
    {
        $svc = app(ReportService::class);
        $big = $this->resultOf('Mary Ann Ganzon');   // 5 respondents
        $small = $this->resultOf('Darrell Abando');  // 2 respondents

        $this->assertContains('Funny and clear', $svc->resultSheetData($big, true)['comments']['strengths']);
        $this->assertFalse($svc->resultSheetData($big, true)['comments_withheld']);

        $this->assertContains('Nice', $svc->resultSheetData($small, false)['comments']['strengths']);
        $teacherView = $svc->resultSheetData($small, true);
        $this->assertSame([], $teacherView['comments']['strengths']);
        $this->assertTrue($teacherView['comments_withheld']);
    }

    public function test_remarks_appear_only_when_approved(): void
    {
        $svc = app(ReportService::class);
        $r = $this->resultOf('Mary Ann Ganzon');
        $r->update(['remarks_positive' => 'Clear lessons.', 'remarks_suggestions' => 'More icebreakers.', 'remarks_status' => 'draft']);
        $this->assertNull($svc->resultSheetData($r->fresh(), true)['remarks']);

        $r->update(['remarks_status' => 'approved']);
        $this->assertSame('Clear lessons.', $svc->resultSheetData($r->fresh(), true)['remarks']['positive']);
    }

    public function test_teacher_summary_respects_the_released_only_flag(): void
    {
        $svc = app(ReportService::class);

        $this->assertSame([], $svc->teacherSummaryData($this->period, $this->ganzon, true)['rows']);

        $this->resultOf('Mary Ann Ganzon')->update(['released_at' => now(), 'release_version' => 1]);
        $data = $svc->teacherSummaryData($this->period, $this->ganzon, true);

        $this->assertCount(1, $data['rows']);
        $this->assertSame('STEM Research 1', $data['rows'][0]['subject']);
        $this->assertSame(5.0, $data['rows'][0]['gwa']);
        $this->assertSame(5.0, $data['overall']);
    }

    public function test_consolidated_groups_by_unit_flags_low_ratings_and_scopes_the_auh(): void
    {
        $auh = $this->employee(['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'RES', 'name' => 'Engineering and Research Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $auh->id, 'is_active' => true,
        ]);
        DB::table('users')->where('id', $this->ganzon->id)->update(['academic_unit_id' => $unit->id]);
        $svc = app(ReportService::class);

        $cid = $svc->consolidatedData($this->period, null, false);
        $names = collect($cid['units'])->pluck('name')->all();
        $this->assertContains('Engineering and Research Unit', $names);
        $this->assertContains('Unassigned', $names);
        $low = collect($cid['units'])->flatMap(fn ($u) => $u['rows'])->firstWhere('teacher', 'Darrell Abando');
        $this->assertTrue($low['low']);   // 3.00 < 4.00
        $this->assertCount(6, $low['sections']);

        // AUH sees only own unit and only released results.
        $this->assertSame([], $svc->consolidatedData($this->period, $auh, true)['units']);
        $this->resultOf('Mary Ann Ganzon')->update(['released_at' => now(), 'release_version' => 1]);
        $this->resultOf('Darrell Abando')->update(['released_at' => now(), 'release_version' => 1]);
        $scoped = $svc->consolidatedData($this->period, $auh, true);
        $this->assertSame(['Engineering and Research Unit'], collect($scoped['units'])->pluck('name')->all());
        $this->assertSame('Mary Ann Ganzon', $scoped['units'][0]['rows'][0]['teacher']);
    }

    public function test_pdf_and_excel_outputs_are_real_files(): void
    {
        $svc = app(ReportService::class);
        $r = $this->resultOf('Mary Ann Ganzon');

        $this->assertStringStartsWith('%PDF', $svc->resultSheetPdf($r, false));
        $this->assertStringStartsWith('%PDF', $svc->teacherPacketPdf($this->period, $this->ganzon, false));
        $this->assertStringStartsWith('%PDF', $svc->consolidatedPdf($this->period, null, false));
        $this->assertStringStartsWith('%PDF', $svc->completionPdf($this->period));
        foreach ([$svc->consolidatedXlsx($this->period, null, false), $svc->summaryXlsx($this->period, null, false), $svc->completionXlsx($this->period)] as $xlsx) {
            $this->assertStringStartsWith('PK', $xlsx);
        }
    }

    public function test_report_endpoints_require_permission_and_write_an_audit_entry(): void
    {
        $r = $this->resultOf('Mary Ann Ganzon');
        $url = route('cid.teacher-evaluations.reports.result', [$this->period, $r]);

        $this->actingAs($this->viewerWith([]))->get($url)->assertForbidden();

        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($cid)->get(route('cid.teacher-evaluations.reports.consolidated', [$this->period, 'xlsx']))->assertOk();
        $this->assertTrue(AuditLog::where('action', 'teacher_eval.report.result')->exists());
    }
}

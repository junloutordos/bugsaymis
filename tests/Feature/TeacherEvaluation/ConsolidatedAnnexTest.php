<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ModerationService;
use App\Services\TeacherEvaluation\ReleaseService;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

/**
 * The consolidated report can carry every student's anonymous comment as an annex (PDF) / second sheet (Excel).
 * Same privacy rules as the teacher's own sheet: hidden comments dropped, small classes withheld, released results
 * read from the frozen release snapshot.
 */
class ConsolidatedAnnexTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny and clear', 'More icebreakers'], ['Helpful', null]]);
        $this->respondAll($a, 3, [['Nice', null], [null, 'Be louder']]);
        $this->finalizePeriod($this->period);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    private function annexRow(array $data, string $teacher): array
    {
        return collect($data['annex'])->flatMap(fn ($u) => $u['rows'])->firstWhere('teacher', $teacher);
    }

    public function test_the_annex_is_only_added_on_request(): void
    {
        $svc = app(ReportService::class);

        $this->assertArrayNotHasKey('annex', $svc->consolidatedData($this->period, null, false));
        $this->assertArrayHasKey('annex', $svc->consolidatedData($this->period, null, false, true));
    }

    public function test_the_annex_lists_individual_comments_and_withholds_small_classes(): void
    {
        $data = app(ReportService::class)->consolidatedData($this->period, null, false, true);

        $big = $this->annexRow($data, 'Mary Ann Ganzon');
        $this->assertFalse($big['withheld']);
        $this->assertSame(5, $big['respondents']);
        $this->assertEqualsCanonicalizing(['Funny and clear', 'Helpful'], $big['comments']['strengths']);
        $this->assertSame(['More icebreakers'], $big['comments']['suggestions']);

        $small = $this->annexRow($data, 'Darrell Abando');
        $this->assertTrue($small['withheld']);
        $this->assertSame([], $small['comments']['strengths']);
        $this->assertSame([], $small['comments']['suggestions']);
    }

    public function test_a_comment_hidden_by_cid_is_left_out(): void
    {
        $result = $this->resultOf('Mary Ann Ganzon');
        $mod = app(ModerationService::class);
        $handle = collect($mod->comments($result)['strengths'])->firstWhere('text', 'Helpful')['handle'];
        $mod->setHidden($result, $handle, 'strengths', true, $this->employee());

        $row = $this->annexRow(app(ReportService::class)->consolidatedData($this->period, null, false, true), 'Mary Ann Ganzon');

        $this->assertSame(['Funny and clear'], $row['comments']['strengths']);
    }

    public function test_a_released_result_reads_the_frozen_snapshot_not_later_edits(): void
    {
        Queue::fake();
        $result = $this->resultOf('Mary Ann Ganzon');
        $result->update(['remarks_status' => 'approved', 'remarks_positive' => 'Clear.', 'remarks_suggestions' => 'Icebreakers.']);
        app(ReleaseService::class)->release($this->period, [$result->id], $this->employee());

        $mod = app(ModerationService::class);
        $handle = collect($mod->comments($result->fresh())['strengths'])->firstWhere('text', 'Helpful')['handle'];
        $mod->setHidden($result->fresh(), $handle, 'strengths', true, $this->employee());   // after release

        $svc = app(ReportService::class);
        $released = $this->annexRow($svc->consolidatedData($this->period, null, true, true), 'Mary Ann Ganzon');
        $this->assertEqualsCanonicalizing(['Funny and clear', 'Helpful'], $released['comments']['strengths']);   // frozen at release

        $live = $this->annexRow($svc->consolidatedData($this->period, null, false, true), 'Mary Ann Ganzon');
        $this->assertSame(['Funny and clear'], $live['comments']['strengths']);
    }

    public function test_the_hr_filing_consolidated_data_includes_the_annex_for_released_results_only(): void
    {
        Queue::fake();
        $svc = app(ReportService::class);
        $this->assertSame([], $svc->filingConsolidatedData($this->period)['annex']);

        $result = $this->resultOf('Mary Ann Ganzon');
        $result->update(['remarks_status' => 'approved', 'remarks_positive' => 'Clear.', 'remarks_suggestions' => 'Icebreakers.']);
        app(ReleaseService::class)->release($this->period, [$result->id], $this->employee());

        $filing = $svc->filingConsolidatedData($this->period);
        $this->assertSame(['Mary Ann Ganzon'], collect($filing['annex'])->flatMap(fn ($u) => $u['rows'])->pluck('teacher')->all());
    }

    public function test_pdf_with_comments_renders_and_excel_gets_a_comments_sheet(): void
    {
        $svc = app(ReportService::class);
        $this->assertStringStartsWith('%PDF', $svc->consolidatedPdf($this->period, null, false, true));

        $path = tempnam(sys_get_temp_dir(), 'ann');
        file_put_contents($path, $svc->consolidatedXlsx($this->period, null, false));
        $book = IOFactory::load($path);
        @unlink($path);

        $this->assertSame(['Consolidated', 'Comments'], $book->getSheetNames());
        $rows = $book->getSheetByName('Comments')->toArray();
        $this->assertSame(['Unit', 'Teacher', 'Grade', 'Subject', 'Type', 'Comment'], $rows[0]);
        $texts = array_column($rows, 5);
        $this->assertContains('Funny and clear', $texts);
        $this->assertContains('Fewer than 5 respondents', $texts);
        $this->assertNotContains('Nice', $texts);   // small class stays withheld
    }

    public function test_the_cid_endpoint_serves_the_pdf_with_comments(): void
    {
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);

        $this->actingAs($cid)->get(route('cid.teacher-evaluations.reports.consolidated', [$this->period, 'pdf']).'?comments=1')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_comment_that_looks_like_a_formula_is_exported_as_plain_text(): void
    {
        $result = $this->resultOf('Mary Ann Ganzon');
        \App\Models\TeacherEvaluation\Response::where('period_id', $this->period->id)->where('teacher_id', $result->teacher_id)
            ->where('strengths', 'Helpful')->update(['strengths' => '=HYPERLINK("http://evil.example","click")']);

        $path = tempnam(sys_get_temp_dir(), 'ann');
        file_put_contents($path, app(ReportService::class)->consolidatedXlsx($this->period, null, false));
        $cell = IOFactory::load($path)->getSheetByName('Comments');
        @unlink($path);

        $found = collect($cell->toArray(null, false, false))->first(fn ($row) => str_starts_with((string) $row[5], '=HYPERLINK'));
        $this->assertNotNull($found, 'the comment should be present');
        foreach ($cell->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $c) {
                $this->assertNotSame('f', $c->getDataType(), 'no cell may be a formula');
            }
        }
    }

    /** An annex far past mPDF's 1 MB single-string limit (a real period has thousands of comments) must still render. */
    public function test_an_annex_larger_than_the_mpdf_html_limit_renders_in_pieces(): void
    {
        $svc = app(ReportService::class);
        $comment = str_repeat('Sir explains the lessons very well and is patient with us. ', 5);   // ~300 chars
        $row = fn ($i) => [
            'teacher' => "Teacher $i", 'subject' => 'Biology', 'grade_level' => 11, 'respondents' => 80, 'withheld' => false,
            'comments' => ['strengths' => array_fill(0, 60, $comment), 'suggestions' => array_fill(0, 40, $comment)],
        ];
        $d = [
            'period' => ['name' => 'Sem 1', 'range' => '', 'school_year' => '2026-2027'], 'sections' => [], 'units' => [],
            'annex' => [['name' => 'Science', 'rows' => array_map($row, range(1, 60))]],
        ];

        $chunks = (new \ReflectionMethod($svc, 'consolidatedChunks'))->invoke($svc, $d);
        $this->assertGreaterThan(1000000, array_sum(array_map('strlen', $chunks)), 'the fixture must exceed the mPDF limit');
        $this->assertLessThan(900000, max(array_map('strlen', $chunks)), 'but no single piece may');

        $pdf = (new \ReflectionMethod($svc, 'writePdf'))->invoke($svc, $chunks, 'L');
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_a_single_oversized_section_fails_with_a_clear_message_not_an_mpdf_error(): void
    {
        $svc = app(ReportService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large to render');
        (new \ReflectionMethod($svc, 'writePdf'))->invoke($svc, ['<p>'.str_repeat('x', 950000).'</p>'], 'P');
    }

    public function test_the_hr_filing_packet_renders_with_the_annex(): void
    {
        Queue::fake();
        $result = $this->resultOf('Mary Ann Ganzon');
        $result->update(['remarks_status' => 'approved', 'remarks_positive' => 'Clear.', 'remarks_suggestions' => 'Icebreakers.']);
        app(ReleaseService::class)->release($this->period, [$result->id], $this->employee());

        $this->assertStringStartsWith('%PDF', app(ReportService::class)->filingPacketPdf($this->period));
    }
}

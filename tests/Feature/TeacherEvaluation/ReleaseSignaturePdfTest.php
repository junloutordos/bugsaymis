<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\PersonNameFormatter;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReleaseSignaturePdfTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5);
        $this->respondAll($a, 3);
        $this->finalizePeriod($this->period);
    }

    private function resultOf($teacher): Result
    {
        return Result::where('teacher_id', $teacher->id)->firstOrFail();
    }

    private function reports(): ReportService
    {
        return app(ReportService::class);
    }

    private function nameOf(Result $r): string
    {
        return app(PersonNameFormatter::class)->formal($r->fresh()->releaseSignature->signer);
    }

    public function test_result_sheet_data_carries_the_release_signature_block(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $r = $this->resultOf($this->abando);

        $block = $this->reports()->resultSheetData($r, true)['release_signature'];

        $this->assertSame($this->nameOf($r), $block['name']);
        $this->assertSame('Chief, Curriculum and Instruction Division', $block['title']);
        $this->assertStringContainsString('/verify/'.$r->releaseSignature->verification_token, $block['verify_url']);
        $this->assertNotEmpty($block['qr_svg_base64']);
        $this->assertStringStartsWith('data:image/png;base64,', $block['signature_uri']);
    }

    public function test_unsigned_legacy_result_has_no_block_and_still_renders(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        Result::where('teacher_id', $this->abando->id)->update(['release_signature_id' => null]); // as if released before signing existed
        $r = $this->resultOf($this->abando);

        $data = $this->reports()->resultSheetData($r, true);

        $this->assertNull($data['release_signature']);
        $this->assertStringNotContainsString('Released and digitally signed', view('teacher-evaluation.pdf.result', ['d' => $data])->render());
    }

    public function test_teacher_summary_view_prints_the_signer(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $r = $this->resultOf($this->abando);

        $html = view('teacher-evaluation.pdf.summary', ['d' => $this->reports()->teacherSummaryData($this->period, $this->abando, true)])->render();

        $this->assertStringContainsString($this->nameOf($r), $html);
        $this->assertStringContainsString('Chief, Curriculum and Instruction Division', $html);
        $this->assertStringContainsString('Released and digitally signed', $html);
    }

    public function test_consolidated_uses_the_most_recent_signature_when_two_exist(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $this->releaseSigned($this->period, [$this->resultOf($this->ganzon)->id]);
        $latest = $this->resultOf($this->ganzon);

        $block = $this->reports()->consolidatedData($this->period, null, true)['release_signature'];

        $this->assertSame($this->nameOf($latest), $block['name']);
    }

    public function test_filing_cover_without_a_signed_release_renders_without_the_block(): void
    {
        $data = $this->reports()->followUpData($this->period);

        $this->assertNull($data['release_signature']);
        $html = view('teacher-evaluation.pdf.filing_cover', ['d' => $data + ['file_code' => 'R-13-CID-206', 'filed_on' => 'Nov 18, 2026']])->render();
        $this->assertStringNotContainsString('Released and digitally signed', $html);
    }

    public function test_filing_cover_prints_the_latest_release_signature(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $r = $this->resultOf($this->abando);

        $data = $this->reports()->followUpData($this->period);

        $this->assertSame($this->nameOf($r), $data['release_signature']['name']);
    }

    public function test_each_pdf_still_builds_with_real_mpdf(): void
    {
        $this->releaseSigned($this->period, Result::pluck('id')->all());

        $this->assertStringStartsWith('%PDF', $this->reports()->teacherPacketPdf($this->period, $this->abando, true));
        $this->assertStringStartsWith('%PDF', $this->reports()->consolidatedPdf($this->period, null, true));
        $this->assertStringStartsWith('%PDF', $this->reports()->filingPacketPdf($this->period));
    }
}

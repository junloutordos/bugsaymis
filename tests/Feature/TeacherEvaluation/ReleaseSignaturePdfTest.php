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

    public function test_consolidated_prints_one_block_per_distinct_release_signature(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $this->releaseSigned($this->period, [$this->resultOf($this->ganzon)->id]);

        $blocks = $this->reports()->consolidatedData($this->period, null, true)['release_signatures'];

        $this->assertCount(2, $blocks);
        $this->assertEqualsCanonicalizing([$this->nameOf($this->resultOf($this->abando)), $this->nameOf($this->resultOf($this->ganzon))], array_column($blocks, 'name'));
        $this->assertSame([1, 1], array_column($blocks, 'count'));
    }

    public function test_internal_cid_prints_never_carry_the_release_signature(): void
    {
        $this->releaseSigned($this->period, Result::pluck('id')->all());
        $r = $this->resultOf($this->abando);

        $this->assertNull($this->reports()->resultSheetData($r, false)['release_signature']);
        $this->assertSame([], $this->reports()->teacherSummaryData($this->period, $this->abando, false)['release_signatures']);
        $this->assertSame([], $this->reports()->consolidatedData($this->period, null, false)['release_signatures']);
    }

    public function test_the_printed_image_and_name_are_frozen_at_signing_time(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $r = $this->resultOf($this->abando);
        $before = $this->reports()->resultSheetData($r, true)['release_signature'];
        $signer = $r->fresh()->releaseSignature->signer;

        // The Chief later replaces the signature image and changes their name.
        \Storage::disk('s3')->put($signer->electronic_signature, 'not-the-old-image');
        $signer->forceFill(['name' => 'Someone Else Entirely'])->save();
        $after = $this->reports()->resultSheetData($r->fresh(), true)['release_signature'];

        $this->assertNotEmpty($before['signature_uri']);
        $this->assertSame($before['signature_uri'], $after['signature_uri']);
        $this->assertSame($before['name'], $after['name']);
    }

    public function test_filing_cover_without_a_signed_release_renders_without_the_block(): void
    {
        $data = $this->reports()->followUpData($this->period);

        $this->assertSame([], $data['release_signatures']);
        $html = view('teacher-evaluation.pdf.filing_cover', ['d' => $data + ['file_code' => 'R-13-CID-206', 'filed_on' => 'Nov 18, 2026']])->render();
        $this->assertStringNotContainsString('Released and digitally signed', $html);
    }

    public function test_filing_cover_prints_the_latest_release_signature(): void
    {
        $this->releaseSigned($this->period, [$this->resultOf($this->abando)->id]);
        $r = $this->resultOf($this->abando);

        $data = $this->reports()->followUpData($this->period);

        $this->assertSame($this->nameOf($r), $data['release_signatures'][0]['name']);
    }

    public function test_each_pdf_still_builds_with_real_mpdf(): void
    {
        $this->releaseSigned($this->period, Result::pluck('id')->all());

        $this->assertStringStartsWith('%PDF', $this->reports()->teacherPacketPdf($this->period, $this->abando, true));
        $this->assertStringStartsWith('%PDF', $this->reports()->consolidatedPdf($this->period, null, true));
        $this->assertStringStartsWith('%PDF', $this->reports()->filingPacketPdf($this->period));
    }
}

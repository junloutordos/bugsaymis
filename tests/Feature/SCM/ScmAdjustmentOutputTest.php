<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\User;
use App\Services\SCM\ScmExcelService;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ScmAdjustmentOutputTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private array $vm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $sid = $this->makeScmStudent('PEÑA', 'Joaquín', 'M');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 95]);
        ScmAttendanceOverride::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $sid,
            'month' => '2026-07', 'category' => 'UA', 'value' => 2, 'reason' => 'Slips were not issued in Q1']);
        ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $sid,
            'incident_date' => '2026-08-05', 'offense' => '=HYPERLINK("x")', 'status' => 'resolved', 'action_taken' => 'Counselling', 'reason' => 'Discipline module not live']);
        $this->vm = app(ScmPacketService::class)->buildLive($this->makeScmPacket());
    }

    public function test_appendix_partial_lists_system_vs_adjusted_values_reasons_and_cases(): void
    {
        $html = view('scm._adjustments', ['adj' => $this->vm['adjustments']])->render();

        foreach (['PEÑA, Joaquín', 'July 2026', 'Unexcused absence', 'Slips were not issued in Q1', 'Discipline module not live', 'Counselling'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    public function test_full_packet_pdf_renders_with_the_appendix_and_single_documents_without(): void
    {
        $pdf = app(ScmPdfService::class);

        $full = $pdf->render($this->vm);
        $single = $pdf->render($this->vm, 'attendance_summary');

        $this->assertSame('%PDF', substr($full, 0, 4));
        $this->assertSame('%PDF', substr($single, 0, 4));
        $this->assertGreaterThan(strlen($single), strlen($full));
    }

    public function test_excel_has_an_adjustments_sheet_with_text_cells_never_formulas(): void
    {
        $path = app(ScmExcelService::class)->build($this->vm);
        $book = IOFactory::load($path);
        @unlink($path);

        $sheet = $book->getSheetByName('Adjustments');
        $this->assertNotNull($sheet);

        $hyperlink = null;
        $texts = [];
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $texts[] = (string) $cell->getValue();
                if ((string) $cell->getValue() === '=HYPERLINK("x")') {
                    $hyperlink = $cell;
                }
            }
        }
        $this->assertNotNull($hyperlink);
        $this->assertSame(DataType::TYPE_STRING, $hyperlink->getDataType());          // user text is a literal, not a formula
        $this->assertContains('Slips were not issued in Q1', $texts);
    }

    public function test_snapshots_from_before_this_feature_still_render(): void
    {
        $old = $this->vm;
        unset($old['adjustments']);

        $this->assertSame('%PDF', substr(app(ScmPdfService::class)->render($old), 0, 4));

        $path = app(ScmExcelService::class)->build($old);
        $book = IOFactory::load($path);
        @unlink($path);
        $this->assertNull($book->getSheetByName('Adjustments'));
    }
}

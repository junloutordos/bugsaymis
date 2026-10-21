<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSummaryReportExcel;
use App\Services\SCM\ScmSummaryReportService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Campus-wide Summary Report for the Scholarship Committee Meeting — reviewers only (they see every section). */
class SummaryReportController extends Controller
{
    public function __construct(private ScmAccess $access, private ScmSummaryReportService $reports)
    {
    }

    public function index(Request $request)
    {
        [$sy, $quarter, $finalOnly] = $this->scope($request);

        return Inertia::render('SCM/SummaryReport', [
            'schoolYears' => SchoolYear::orderByDesc('start_date')->get(['id', 'name', 'is_current']),
            'report' => $this->reports->build($sy, $quarter, $finalOnly),
        ]);
    }

    public function pdf(Request $request, ScmPdfService $pdf)
    {
        [$sy, $quarter, $finalOnly] = $this->scope($request);
        $bytes = $pdf->renderSummary($this->reports->build($sy, $quarter, $finalOnly));

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($sy, $quarter).'.pdf"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    public function xlsx(Request $request, ScmSummaryReportExcel $excel)
    {
        [$sy, $quarter, $finalOnly] = $this->scope($request);
        $path = $excel->build($this->reports->build($sy, $quarter, $finalOnly));

        return response()->download($path, $this->filename($sy, $quarter).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** @return array{0:SchoolYear,1:int,2:bool} */
    private function scope(Request $request): array
    {
        $sy = $request->filled('school_year_id')
            ? SchoolYear::find($request->integer('school_year_id'))
            : (SchoolYear::where('is_current', true)->first() ?? SchoolYear::orderByDesc('start_date')->first());
        abort_unless($sy, 404, 'No school year configured.');
        // Same test as "can see every section": the report spans sections the user may not otherwise open.
        abort_unless($this->access->visibleSectionIds($request->user(), $sy->id) === null, 403);

        return [$sy, min(4, max(1, $request->integer('quarter', 1))), $request->boolean('final')];
    }

    private function filename(SchoolYear $sy, int $quarter): string
    {
        return 'SCM_Summary_Report_Q'.$quarter.'_'.trim(preg_replace('/[^A-Za-z0-9]+/', '-', $sy->name), '-');
    }
}

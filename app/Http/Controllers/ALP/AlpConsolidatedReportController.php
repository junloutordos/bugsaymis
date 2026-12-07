<?php

namespace App\Http\Controllers\ALP;

use App\Exports\AlpConsolidatedReportExport;
use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ALP\AlpConsolidatedReportService;
use App\Services\ALP\AlpPdfService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/** SWR-2026-0075: the eight consolidated ALP reports, on screen, as PDF and as Excel. */
class AlpConsolidatedReportController extends Controller
{
    public function __construct(private AlpConsolidatedReportService $reports) {}

    public function show(Request $request, string $report)
    {
        [$schoolYear, $data] = $this->load($request, $report);

        return Inertia::render('CID/ALP/ConsolidatedReport', [
            'report' => $data,
            'links' => collect(AlpConsolidatedReportService::TITLES)->map(fn ($title, $key) => ['key' => $key, 'title' => $title])->values(),
            'schoolYears' => SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']),
            'selectedSchoolYearId' => $schoolYear?->id,
        ]);
    }

    public function pdf(Request $request, string $report, AlpPdfService $pdf)
    {
        [$schoolYear, $data] = $this->load($request, $report);

        return response($pdf->consolidatedReport($data, $schoolYear?->name ?? '—'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($report, $schoolYear?->name).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function excel(Request $request, string $report)
    {
        [$schoolYear, $data] = $this->load($request, $report);

        return Excel::download(new AlpConsolidatedReportExport($data, $schoolYear?->name ?? '—'), $this->filename($report, $schoolYear?->name).'.xlsx');
    }

    private function load(Request $request, string $report): array
    {
        abort_unless(isset(AlpConsolidatedReportService::TITLES[$report]), 404);
        $request->validate(['school_year_id' => ['nullable', 'integer']]);
        $schoolYear = SchoolYear::find($request->integer('school_year_id')) ?? SchoolYear::where('is_current', true)->first();
        $cycles = $this->reports->cycles($request->user(), $schoolYear?->id);

        return [$schoolYear, $this->reports->build($report, $cycles)];
    }

    private function filename(string $report, ?string $schoolYear): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '-', 'ALP-'.AlpConsolidatedReportService::TITLES[$report].'-'.($schoolYear ?? 'all'));
    }
}

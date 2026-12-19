<?php

namespace App\Http\Controllers\IHeat;

use App\Exports\IHeatRosterExport;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Services\IHeat\IHeatAccess;
use App\Services\IHeat\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends IHeatController
{
    public function __construct(private ReportService $reports, private IHeatAccess $access) {}

    public function index(Request $request)
    {
        $this->authorizeReports();
        $cycle = $this->cycle($request);

        return Inertia::render('IHeat/Reports', [
            'abilities' => $this->abilities(),
            'cycles'    => Cycle::orderByDesc('opens_on')->orderByDesc('id')->get(['id', 'name']),
            'cycle'     => $cycle ? ['id' => $cycle->id, 'name' => $cycle->name] : null,
            'divisions' => $cycle ? $this->reports->roster($cycle)['divisions'] : [],
            'totals'    => $cycle ? $this->reports->roster($cycle)['totals'] : ['approved' => 0, 'high' => 0, 'low' => 0, 'pending' => 0],
        ]);
    }

    public function roster(Request $request)
    {
        $this->authorizeReports();
        $cycle = $this->cycle($request);
        abort_unless($cycle, 404, 'No cycle to report on.');
        $report = $this->reports->roster($cycle);
        $slug   = 'iHEAT_Roster_'.preg_replace('/[^A-Za-z0-9]+/', '_', $cycle->name);

        if ($request->query('format') === 'xlsx') {
            return Excel::download(new IHeatRosterExport($report), $slug.'.xlsx');
        }

        return $this->pdfResponse($this->reports->pdf('pdf.iheat-roster', ['report' => $report], 'iHEAT roster — '.$cycle->name, true), $slug.'.pdf');
    }

    /** The final result of one approved assessment: the employee it belongs to, and committee members. */
    public function assessment(Assessment $assessment)
    {
        $me = Auth::user();
        abort_unless($assessment->user_id === $me->id || $this->access->canReview($me) || $this->access->canManage($me), 403);
        abort_unless($assessment->status === Assessment::APPROVED, 404, 'The final result is available once the committee approves.');

        $pdf = $this->reports->pdf('pdf.iheat-assessment', $this->reports->assessment($assessment), 'iHEAT final result — '.$assessment->reference());

        return $this->pdfResponse($pdf, $assessment->reference().'.pdf');
    }

    private function authorizeReports(): void
    {
        $me = Auth::user();
        abort_unless($this->access->canReview($me) || $this->access->canManage($me), 403, 'iHEAT reports are for the committee and HR.');
    }

    private function cycle(Request $request): ?Cycle
    {
        return ($request->filled('cycle') ? Cycle::find($request->integer('cycle')) : null)
            ?? Cycle::current() ?? Cycle::orderByDesc('opens_on')->orderByDesc('id')->first();
    }

    private function pdfResponse(string $bytes, string $filename): StreamedResponse
    {
        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$filename.'"', 'Content-Length' => strlen($bytes),
        ]);
    }
}

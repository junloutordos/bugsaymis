<?php

namespace App\Http\Controllers\IHeat;

use App\Exports\IHeatRosterExport;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Services\IHeat\IHeatAccess;
use App\Services\IHeat\IHeatSigningService;
use App\Services\IHeat\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends IHeatController
{
    public function __construct(private ReportService $reports, private IHeatAccess $access, private IHeatSigningService $signing) {}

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
            'sign'      => $cycle ? $this->signing->rosterBlock($cycle) : null,
            'canSign'   => $cycle ? app(\App\Services\HR\HazardCommitteeService::class)->isMember(Auth::user()) : false,
            'hasPin'    => (bool) Auth::user()->signature_pin,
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

        $block     = $this->signing->rosterBlock($cycle);
        $certified = $block['state'] === 'certified';
        $pdf = $this->reports->pdf('pdf.iheat-roster', [
            'report' => $report, 'sign_block' => $block, 'certified' => $certified,
            'sig_footer' => $this->signing->footer(Cycle::class, $cycle->id),
        ], 'iHEAT roster — '.$cycle->name, true, $certified ? null : 'UNSIGNED DRAFT');

        return $this->pdfResponse($pdf, $slug.'.pdf');
    }

    /** One assessment, printable from submission on: final once approved, otherwise stamped provisional. The owner, committee members and iHEAT managers only. */
    public function assessment(Assessment $assessment)
    {
        $me = Auth::user();
        abort_unless($assessment->user_id === $me->id || $this->access->canReview($me) || $this->access->canManage($me), 403);
        abort_if($assessment->status === Assessment::DRAFT, 404, 'Submit the assessment first; there is nothing to print yet.');

        $block = $this->signing->assessmentBlock($assessment);
        // While the committee is still deciding, the employee sees their own signature only: who has approved is the committee's business until the result is final.
        $anonymous = $assessment->user_id === $me->id && $assessment->status !== Assessment::APPROVED;
        if ($anonymous) {
            $block['committee'] = [];
        }
        $data = $this->reports->assessment($assessment) + [
            'signatures' => $block,
            'sig_footer' => $this->signing->footer(Assessment::class, $assessment->id, $anonymous ? $assessment->user_id : null),
        ];
        $pdf = $this->reports->pdf('pdf.iheat-assessment', $data, ($data['is_final'] ? 'iHEAT final result — ' : 'iHEAT assessment (provisional) — ').$assessment->reference());

        return $this->pdfResponse($pdf, $assessment->reference().'.pdf');
    }

    /** A committee member certifies the cycle roster with their PIN or passkey. */
    public function signRoster(Request $request, Cycle $cycle)
    {
        $data = $request->validate(['pin' => 'nullable|string|max:64', 'roster_hash' => 'required|string|size:64']);
        $this->signing->signRoster($cycle, Auth::user(), $data['pin'] ?? null, $data['roster_hash']);

        return $request->wantsJson() ? response()->json(['ok' => true, 'sign' => $this->signing->rosterBlock($cycle)]) : back()->with('success', 'You signed the roster.');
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
